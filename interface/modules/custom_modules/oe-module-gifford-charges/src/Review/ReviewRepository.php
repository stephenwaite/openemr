<?php

/**
 * What the Gifford review page shows and changes: unmapped payers and held lines.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Review;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Model\Address;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Parse\ChargeRowParser;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Payer\PatientPayers;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Payer\PayerMap;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\BcbsvtPriorApproval;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\ChargePoster;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\GenericPayers;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\HoldCodes;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\PriceBook;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\SupplementFirst;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Reader\RawRow;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Stage\LineStatus;
use OpenEMR\Common\Database\QueryUtils;

final readonly class ReviewRepository
{
    /** The start of the problem posting gives a corrected re-send. */
    public const CORRECTION_PREFIX = 'corrected re-send?';

    /** The start of the problem posting gives a possible repeat procedure. */
    public const REPEAT_PREFIX = 'repeat procedure?';

    /** Modifiers a repeat procedure can be posted with. */
    public const REPEAT_MODIFIERS = ['76', '77'];

    public function __construct(
        private ChargeRowParser $parser,
        private PayerMap $payers,
        private PatientPayers $patientPayers = new PatientPayers(),
    ) {
    }

    /**
     * The policies of a held line's row that Gifford sends under a generic payer and no
     * person has chosen an insurance company for yet.
     *
     * @param array<string, string> $raw
     * @return list<array{rank: int, mnemonic: string, name: string}>
     */
    private function genericPayers(string $mrn, int $lineNumber, array $raw): array
    {
        $waiting = [];
        foreach ($this->parser->parse(new RawRow($lineNumber, $raw))->policies as $policy) {
            if (GenericPayers::holds($policy->payerMnemonic) && $this->patientPayers->find($mrn, $policy->payerMnemonic, $policy->memberId) === null) {
                $waiting[] = ['rank' => $policy->rank, 'mnemonic' => $policy->payerMnemonic, 'name' => $policy->payerName];
            }
        }

        return $waiting;
    }

    /**
     * The insurance company a held line's policy under a generic payer is billed to, for
     * this visit and every later one of the patient with that policy. The line posts on the
     * next run.
     *
     * @return list<string> what is wrong; [] when the choice was saved
     */
    public function choosePayer(int $lineId, int $rank, int $insuranceCompanyId, int $userId, \DateTimeImmutable $at): array
    {
        $line = QueryUtils::querySingleRow(
            'SELECT `mrn`, `line_number`, `raw_json` FROM `gifford_charge_line` WHERE `id` = ? AND `status` = ?',
            [$lineId, LineStatus::Held->value]
        );
        if (!is_array($line)) {
            return ['that line is no longer held'];
        }
        $active = QueryUtils::fetchSingleValue('SELECT `id` FROM `insurance_companies` WHERE `id` = ? AND `inactive` = 0', 'id', [$insuranceCompanyId]);
        if ($active === null) {
            return ['choose an insurance company from the list'];
        }
        $parsed = $this->parser->parse(new RawRow(self::int($line['line_number'] ?? null), self::raw($line['raw_json'] ?? null)));
        foreach ($parsed->policies as $policy) {
            if ($policy->rank === $rank && GenericPayers::holds($policy->payerMnemonic)) {
                $this->patientPayers->choose(self::text($line['mrn'] ?? null), $policy->payerMnemonic, $policy->memberId, $insuranceCompanyId, $userId, $at);

                return [];
            }
        }

        return ['that line has no generic payer in that place'];
    }

    /**
     * Held lines, oldest file first.
     *
     * @return list<HeldLine>
     */
    public function heldLines(): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT l.`id`, l.`line_number`, l.`visit_number`, l.`mrn`, l.`accession`, l.`date_of_service`, l.`code`,'
            . ' l.`raw_json`, l.`problems_json`, l.`released`, l.`added_modifier`, b.`file_name`, b.`received_at`'
            . ' FROM `gifford_charge_line` AS l JOIN `gifford_charge_batch` AS b ON b.`id` = l.`batch_id`'
            . ' WHERE l.`status` = ? ORDER BY l.`batch_id`, l.`line_number`',
            [LineStatus::Held->value]
        );

        $lines = [];
        foreach ($rows as $row) {
            $raw = self::raw($row['raw_json'] ?? null);
            $problems = [];
            $decoded = json_decode(self::text($row['problems_json'] ?? null), true);
            foreach (is_array($decoded) ? $decoded : [] as $problem) {
                if (is_string($problem)) {
                    $problems[] = $problem;
                }
            }
            $lines[] = new HeldLine(
                self::int($row['id'] ?? null),
                self::text($row['file_name'] ?? null),
                self::int($row['line_number'] ?? null),
                self::text($row['received_at'] ?? null),
                self::text($row['visit_number'] ?? null),
                self::text($row['mrn'] ?? null),
                trim(($raw['pat_last'] ?? '') . ', ' . ($raw['pat_first'] ?? ''), ', '),
                self::text($row['accession'] ?? null),
                self::text($row['date_of_service'] ?? null),
                self::text($row['code'] ?? null),
                $problems,
                array_filter($problems, static fn (string $p): bool => str_starts_with($p, self::CORRECTION_PREFIX)) !== [],
                array_filter($problems, static fn (string $p): bool => str_starts_with($p, self::REPEAT_PREFIX)) !== [],
                self::int($row['released'] ?? null) === 1,
                self::text($row['added_modifier'] ?? null),
                ReportView::fromRaw($raw),
                array_filter($problems, static fn (string $p): bool => str_starts_with($p, PriceBook::EXPECTED_DENIAL_PREFIX)) !== [],
                array_filter($problems, static fn (string $p): bool => str_starts_with($p, ChargePoster::CCI_PREFIX)) !== [],
                array_filter($problems, static fn (string $p): bool => str_starts_with($p, ChargePoster::REFERRER_PREFIX)) !== [],
                array_filter($problems, static fn (string $p): bool => str_starts_with($p, HoldCodes::PREFIX)) !== [],
                array_filter($problems, static fn (string $p): bool => str_starts_with($p, ChargePoster::ACCIDENT_PREFIX)) !== [],
                $this->genericPayers(self::text($row['mrn'] ?? null), self::int($row['line_number'] ?? null), $raw),
                array_filter($problems, static fn (string $p): bool => str_starts_with($p, BcbsvtPriorApproval::PREFIX)) !== [],
                array_filter($problems, static fn (string $p): bool => str_starts_with($p, ChargePoster::CCI_PAIR_PREFIX)) !== [],
                array_filter($problems, static fn (string $p): bool => str_starts_with($p, ChargePoster::LIFETIME_PREFIX)) !== [],
                array_filter($problems, static fn (string $p): bool => str_starts_with($p, SupplementFirst::PREFIX)) !== [],
                GiffordDetails::fromRaw($raw),
                array_filter($problems, static fn (string $p): bool => str_starts_with($p, ChargePoster::SMOKING_PREFIX)) !== [],
            );
        }

        return $lines;
    }

    /**
     * Payer mnemonics on held lines that aren't mapped, by mnemonic.
     *
     * @return list<UnmappedPayer>
     */
    public function unmappedPayers(): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT l.`line_number`, l.`raw_json`, b.`received_at` FROM `gifford_charge_line` AS l'
            . ' JOIN `gifford_charge_batch` AS b ON b.`id` = l.`batch_id` WHERE l.`status` = ? ORDER BY l.`batch_id`',
            [LineStatus::Held->value]
        );
        /** @var array<string, array{name: string, lines: int, first: string, address: Address}> $found */
        $found = [];
        $mapped = [];
        foreach ($rows as $row) {
            $parsed = $this->parser->parse(new RawRow(self::int($row['line_number'] ?? null), self::raw($row['raw_json'] ?? null)));
            foreach ($parsed->policies as $policy) {
                $mnemonic = strtoupper($policy->payerMnemonic);
                $mapped[$mnemonic] ??= $this->payers->insuranceCompanyId($mnemonic) !== null;
                if ($mapped[$mnemonic]) {
                    continue;
                }
                $found[$mnemonic] ??= ['name' => $policy->payerName, 'lines' => 0, 'first' => self::text($row['received_at'] ?? null), 'address' => $policy->payerAddress];
                $found[$mnemonic]['lines']++;
                if ($found[$mnemonic]['address']->street === '') {
                    $found[$mnemonic]['address'] = $policy->payerAddress;
                }
            }
        }
        ksort($found);

        $payers = [];
        foreach ($found as $mnemonic => $f) {
            $payers[] = new UnmappedPayer($mnemonic, $f['name'], $f['lines'], $f['first'], $f['address']);
        }

        return $payers;
    }

    /**
     * Insurance companies to map a mnemonic to: active ones, by name.
     *
     * @return list<array{id: int, label: string}>
     */
    public function insuranceCompanies(): array
    {
        $companies = [];
        foreach (QueryUtils::fetchRecords('SELECT `id`, `name`, `cms_id` FROM `insurance_companies` WHERE `inactive` = 0 ORDER BY `name`, `id`') as $row) {
            $payerId = self::text($row['cms_id'] ?? null);
            $companies[] = [
                'id' => self::int($row['id'] ?? null),
                'label' => self::text($row['name'] ?? null) . ($payerId === '' ? ' (paper)' : ' (' . $payerId . ')'),
            ];
        }

        return $companies;
    }

    public function companyExists(int $id): bool
    {
        return QueryUtils::fetchSingleValue('SELECT `id` FROM `insurance_companies` WHERE `id` = ?', 'id', [$id]) !== null;
    }

    /**
     * Mark a held line skipped: it is never posted. Returns false when it isn't held.
     */
    public function skip(int $lineId, \DateTimeImmutable $at): bool
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `gifford_charge_line` SET `status` = ?, `updated_at` = ? WHERE `id` = ? AND `status` = ?',
            [LineStatus::Skipped->value, $at->format('Y-m-d H:i:s'), $lineId, LineStatus::Held->value]
        );

        return QueryUtils::affectedRows() > 0;
    }

    /**
     * Put a skipped line back to held, with the problems it was held for, so a person can
     * release or fix it after all. Returns false when the line isn't skipped.
     */
    public function unskip(int $lineId, \DateTimeImmutable $at): bool
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `gifford_charge_line` SET `status` = ?, `updated_at` = ? WHERE `id` = ? AND `status` = ?',
            [LineStatus::Held->value, $at->format('Y-m-d H:i:s'), $lineId, LineStatus::Skipped->value]
        );

        return QueryUtils::affectedRows() > 0;
    }

    /**
     * Lines skipped since this time, the latest first.
     *
     * @return list<SkippedLine>
     */
    public function skippedLines(\DateTimeImmutable $since): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT l.`id`, l.`line_number`, l.`visit_number`, l.`mrn`, l.`accession`, l.`date_of_service`, l.`code`,'
            . ' l.`raw_json`, l.`updated_at`, b.`file_name`'
            . ' FROM `gifford_charge_line` AS l JOIN `gifford_charge_batch` AS b ON b.`id` = l.`batch_id`'
            . ' WHERE l.`status` = ? AND l.`updated_at` >= ? ORDER BY l.`updated_at` DESC, l.`id` DESC',
            [LineStatus::Skipped->value, $since->format('Y-m-d H:i:s')]
        );
        $lines = [];
        foreach ($rows as $row) {
            $raw = self::raw($row['raw_json'] ?? null);
            $lines[] = new SkippedLine(
                self::int($row['id'] ?? null),
                self::text($row['file_name'] ?? null),
                self::int($row['line_number'] ?? null),
                trim(($raw['pat_last'] ?? '') . ', ' . ($raw['pat_first'] ?? ''), ', '),
                self::text($row['mrn'] ?? null),
                self::text($row['visit_number'] ?? null),
                self::text($row['date_of_service'] ?? null),
                self::text($row['code'] ?? null),
                self::text($row['accession'] ?? null),
                self::text($row['updated_at'] ?? null),
            );
        }

        return $lines;
    }

    /**
     * Let a line held as a corrected re-send, for Gifford's GZ modifier, by an NCCI edit, for want
     * of a referring provider, an accident date or BCBSVT's authorization number, or as a repeat
     * procedure with the modifier to add (76 or 77), post on the next run. Returns false
     * when it isn't held.
     */
    public function release(int $lineId, \DateTimeImmutable $at, string $addModifier = ''): bool
    {
        if ($addModifier !== '' && !in_array($addModifier, self::REPEAT_MODIFIERS, true)) {
            throw new \InvalidArgumentException('A repeat procedure is posted with modifier 76 or 77');
        }
        QueryUtils::sqlStatementThrowException(
            'UPDATE `gifford_charge_line` SET `released` = 1, `added_modifier` = ?, `updated_at` = ? WHERE `id` = ? AND `status` = ?',
            [$addModifier, $at->format('Y-m-d H:i:s'), $lineId, LineStatus::Held->value]
        );

        return QueryUtils::affectedRows() > 0;
    }

    /**
     * Post an accession's charge that has not posted yet with another procedure code than
     * Gifford sent (the report shows a venous study charged as an arterial one, say). Every
     * waiting line of the accession with the code $from changes. The code Gifford sent stays
     * in the line's row; changing back to it undoes the change. The new code must be an
     * active code of the same type on the site.
     *
     * @return list<string> what is wrong; [] when the change was saved
     */
    public function changeCode(string $accession, string $from, string $to, \DateTimeImmutable $at): array
    {
        $accession = trim($accession);
        $from = strtoupper(trim($from));
        $to = strtoupper(trim($to));
        if ($accession === '' || preg_match('/^[A-Z0-9]{5}$/', $from) !== 1 || preg_match('/^[A-Z0-9]{5}$/', $to) !== 1) {
            return ['give the accession, the code on the charge now and the code to post, each code 5 letters or digits'];
        }
        if ($from === $to) {
            return ['the charge already has that code'];
        }
        $waiting = [LineStatus::Staged->value, LineStatus::Held->value];
        $lines = QueryUtils::fetchRecords(
            'SELECT `id`, `raw_json` FROM `gifford_charge_line` WHERE `accession` = ? AND `code` = ? AND `status` IN (?, ?)',
            [$accession, $from, ...$waiting]
        );
        if ($lines === []) {
            return [sprintf('accession %s has no %s charge waiting to post', $accession, $from)];
        }
        $changes = [];
        foreach ($lines as $line) {
            $raw = self::raw($line['raw_json'] ?? null);
            $cpt = strtoupper($raw['chg_cpt'] ?? '');
            $sent = $cpt !== '' ? $cpt : strtoupper($raw['chg_hcpcs'] ?? '');
            $codeType = $cpt !== '' ? 'CPT4' : 'HCPCS';
            if ($to !== $sent) {
                $found = QueryUtils::fetchSingleValue(
                    'SELECT COUNT(*) AS n FROM `codes` AS c JOIN `code_types` AS t ON t.`ct_id` = c.`code_type`'
                    . ' WHERE t.`ct_key` = ? AND c.`code` = ? AND c.`active` = 1',
                    'n',
                    [$codeType, $to]
                );
                if (!is_numeric($found) || (int) $found === 0) {
                    return [sprintf('%s is not an active %s code on this site', $to, $codeType)];
                }
            }
            $changes[] = [$to === $sent ? '' : $to, self::int($line['id'] ?? null)];
        }
        foreach ($changes as [$changed, $lineId]) {
            QueryUtils::sqlStatementThrowException(
                'UPDATE `gifford_charge_line` SET `changed_code` = ?, `code` = ?, `updated_at` = ? WHERE `id` = ? AND `status` IN (?, ?)',
                [$changed, $to, $at->format('Y-m-d H:i:s'), $lineId, ...$waiting]
            );
        }

        return [];
    }

    /**
     * @return array<string, string>
     */
    private static function raw(mixed $json): array
    {
        $decoded = json_decode(self::text($json), true);
        $values = [];
        foreach (is_array($decoded) ? $decoded : [] as $column => $value) {
            if (is_string($column) && is_string($value)) {
                $values[$column] = $value;
            }
        }

        return $values;
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value) => (string) $value,
            default => '',
        };
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
