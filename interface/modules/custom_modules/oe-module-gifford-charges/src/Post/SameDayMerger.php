<?php

/**
 * Puts the visits of a day that were posted to encounters of their own on one encounter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Post;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Model\ParsedRow;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Parse\ChargeRowParser;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Reader\RawRow;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Stage\LineStatus;
use OpenEMR\Common\Database\QueryUtils;

/**
 * Before the import put a day's visits on one encounter (ChargePoster::sharableEncounter),
 * every Gifford visit number got its own, so a patient seen twice in a day has two claims.
 * This is the one-time repair for those not yet billed, by the same rule: the visits agree
 * in what a claim carries once, no charge of either encounter is billed, each visit's
 * referring provider is an NPI, and the referring providers are the same unless every
 * payer is billed electronically.
 *
 * A merge moves the later encounter's charges, measure codes and the diagnoses the earlier
 * one lacks onto the earlier one, points the Gifford lines there, and deletes the emptied
 * encounter: while it kept the visit number, the visit's late charges would go back on it.
 * It is left for a person whenever the encounter holds more than the import wrote (see
 * MergeSkip).
 */
final readonly class SameDayMerger
{
    /** An 837P carries twelve diagnoses. */
    private const MAX_DIAGNOSES = 12;

    /** The forms the import gives an encounter. */
    private const IMPORT_FORMS = ['newpatient', 'misc_billing_options'];

    /** Columns of form_misc_billing_options that say whose form it is, not what it says. */
    private const FORM_IDENTITY = ['id', 'date', 'pid', 'user', 'groupname', 'authorized', 'activity', 'encounter'];

    private const POLICY_TYPES = ['primary', 'secondary', 'tertiary'];

    public function __construct(
        private ChargeLineRepository $lines = new ChargeLineRepository(),
        private ChargeRowParser $parser = new ChargeRowParser(),
        private SiteWriter $site = new SiteWriter(),
    ) {
    }

    /**
     * Every encounter that shares a patient and day with an earlier one holding Gifford
     * charges: merged into it (when $apply), or the reason it is left.
     *
     * @param ?int $onlyPid only this patient's days
     * @param ?\Closure(SameDayMerge): void $merged called after each merge is written, with its saved rows
     * @return list<SameDayMerge>
     */
    public function run(bool $apply, ?int $onlyPid = null, ?\Closure $merged = null): array
    {
        $outcomes = [];
        foreach ($this->days($onlyPid) as ['mrn' => $mrn, 'pid' => $pid, 'date' => $date]) {
            $day = new \DateTimeImmutable($date);
            /** @var array<int, list<ParsedRow>> $visits each encounter's visits, by their first posted row */
            $visits = [];
            foreach ($this->lines->postedVisits($mrn, $day) as $visit) {
                $visits[$visit['encounter']][] = $this->parser->parse(new RawRow(0, $visit['raw']));
            }
            ksort($visits);
            /** @var array<int, list<ParsedRow>> $kept the encounters staying, each a place the later ones may go */
            $kept = [];
            foreach ($visits as $encounter => $rows) {
                if ($this->site->encounterOn($pid, $encounter, $day) === null) {
                    $outcomes[] = new SameDayMerge($pid, $date, $encounter, null, MergeSkip::Gone);
                    continue;
                }
                $into = null;
                $reason = null;
                foreach ($kept as $target => $targetRows) {
                    $why = $this->whyNot($pid, $day, $encounter, $rows, $target, $targetRows);
                    if ($why === null) {
                        $into = $target;
                        break;
                    }
                    $reason ??= $why;
                }
                if ($into === null) {
                    $kept[$encounter] = $rows;
                    if ($reason !== null) {
                        $outcomes[] = new SameDayMerge($pid, $date, $encounter, null, $reason);
                    }
                    continue;
                }
                $outcome = new SameDayMerge($pid, $date, $encounter, $into, null, $apply ? $this->merge($pid, $encounter, $into) : []);
                if ($apply && $merged !== null) {
                    $merged($outcome);
                }
                $kept[$into] = [...$kept[$into], ...$rows];
                $outcomes[] = $outcome;
            }
        }

        return $outcomes;
    }

    /**
     * The patients and days with posted Gifford charges on more than one encounter.
     *
     * @return list<array{mrn: string, pid: int, date: string}>
     */
    private function days(?int $onlyPid): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT `mrn`, `pid`, `date_of_service` FROM `gifford_charge_line`'
            . ' WHERE `status` = ? AND `encounter` IS NOT NULL AND `pid` IS NOT NULL' . ($onlyPid === null ? '' : ' AND `pid` = ?')
            . ' GROUP BY `mrn`, `pid`, `date_of_service` HAVING COUNT(DISTINCT `encounter`) > 1'
            . ' ORDER BY `date_of_service`, `pid`',
            $onlyPid === null ? [LineStatus::Posted->value] : [LineStatus::Posted->value, $onlyPid]
        );

        return array_map(static fn (array $row): array => [
            'mrn' => self::text($row['mrn'] ?? null),
            'pid' => self::int($row['pid'] ?? null),
            'date' => self::text($row['date_of_service'] ?? null),
        ], $rows);
    }

    /**
     * Why encounter $from cannot go on encounter $onto; null when it can.
     *
     * @param list<ParsedRow> $rows the visits on $from
     * @param list<ParsedRow> $ontoRows the visits on $onto
     */
    private function whyNot(int $pid, \DateTimeImmutable $day, int $from, array $rows, int $onto, array $ontoRows): ?MergeSkip
    {
        $source = $this->encounterRow($pid, $from);
        $target = $this->encounterRow($pid, $onto);
        if ($source === null || $target === null) {
            return MergeSkip::Gone;
        }
        if ($this->site->isBilled($pid, $from)) {
            return MergeSkip::Billed;
        }
        if ($this->site->isBilled($pid, $onto)) {
            return MergeSkip::OtherBilled;
        }
        if ($this->count('SELECT COUNT(*) AS n FROM `claims` WHERE `patient_id` = ? AND `encounter_id` = ?', [$pid, $from]) > 0) {
            return MergeSkip::ClaimHistory;
        }
        if (
            $this->count('SELECT COUNT(*) AS n FROM `ar_activity` WHERE `pid` = ? AND `encounter` = ? AND `deleted` IS NULL', [$pid, $from]) > 0
            || trim(self::text($source['billing_note'] ?? null)) !== ''
            || trim(self::text($source['invoice_refno'] ?? null)) !== ''
            || self::int($source['last_level_billed'] ?? null) > 0
            || self::int($source['last_level_closed'] ?? null) > 0
            || self::int($source['stmt_count'] ?? null) > 0
            || self::int($source['in_collection'] ?? null) > 0
        ) {
            return MergeSkip::Worked;
        }
        $forms = array_map(
            self::text(...),
            QueryUtils::fetchTableColumn('SELECT `formdir` FROM `forms` WHERE `pid` = ? AND `encounter` = ?', 'formdir', [$pid, $from])
        );
        if (array_diff($forms, self::IMPORT_FORMS) !== [] || count(array_keys($forms, 'misc_billing_options', true)) > 1) {
            return MergeSkip::OtherForms;
        }
        if (
            $this->count('SELECT COUNT(*) AS n FROM `issue_encounter` WHERE `pid` = ? AND `encounter` = ?', [$pid, $from]) > 0
            || $this->count('SELECT COUNT(*) AS n FROM `documents` WHERE `foreign_id` = ? AND `encounter_id` = ?', [$pid, $from]) > 0
            || $this->count('SELECT COUNT(*) AS n FROM `procedure_order` WHERE `patient_id` = ? AND `encounter_id` = ?', [$pid, $from]) > 0
            || $this->count('SELECT COUNT(*) AS n FROM `drug_sales` WHERE `pid` = ? AND `encounter` = ?', [$pid, $from]) > 0
        ) {
            return MergeSkip::Linked;
        }

        foreach ($rows as $row) {
            foreach ($ontoRows as $other) {
                if (!ChargePoster::sameClaim($row, $other)) {
                    return MergeSkip::DiffersOnClaim;
                }
            }
        }
        $place = self::place($target['pos_code'] ?? null);
        foreach (['facility_id', 'billing_facility'] as $column) {
            if (self::int($source[$column] ?? null) !== self::int($target[$column] ?? null)) {
                return MergeSkip::Facility;
            }
        }
        if ($place === null || self::place($source['pos_code'] ?? null) !== $place) {
            return MergeSkip::Facility;
        }
        $referrers = [];
        foreach ($rows as $row) {
            $visit = $row->encounter;
            if ($visit === null || $visit->placeOfService !== $place) {
                return MergeSkip::Facility;
            }
            if (!ChargePoster::isNpi($visit->referringNpi)) {
                return MergeSkip::NoReferrer;
            }
            $referrers[] = $visit->referringNpi;
        }
        // The file's referring provider is what the claim will name on this visit's lines.
        $referrerId = self::int($source['referring_provider_id'] ?? null);
        if (!in_array($this->npiOf($referrerId), $referrers, true)) {
            return MergeSkip::ReferrerChanged;
        }
        $ordererId = self::int($source['ordering_provider_id'] ?? null);
        if ($ordererId > 0 && $ordererId !== $referrerId) {
            return MergeSkip::OrdererChanged;
        }
        $onPaper = false;
        foreach ($this->payersOn($pid, $day) as $companyId) {
            $onPaper = $onPaper || !$this->site->isElectronic($companyId);
        }
        // A paper claim has room for one referring provider.
        $named = $referrers;
        foreach ($ontoRows as $other) {
            $named[] = $other->encounter->referringNpi ?? '';
        }
        if ($onPaper && count(array_unique($named)) > 1) {
            return MergeSkip::PaperReferrers;
        }
        if ($this->billingOptions($pid, $from) !== $this->billingOptions($pid, $onto)) {
            return MergeSkip::BillingOptions;
        }
        $diagnoses = $this->count(
            "SELECT COUNT(DISTINCT `code`) AS n FROM `billing` WHERE `pid` = ? AND `encounter` IN (?, ?) AND `code_type` = 'ICD10' AND `activity` = 1",
            [$pid, $from, $onto]
        );

        return $diagnoses > self::MAX_DIAGNOSES ? MergeSkip::TooManyDiagnoses : null;
    }

    /**
     * Move what encounter $from holds onto $onto and delete it.
     *
     * @return array<string, mixed> the rows as they were
     */
    private function merge(int $pid, int $from, int $onto): array
    {
        return QueryUtils::inTransaction(function () use ($pid, $from, $onto): array {
            $source = $this->encounterRow($pid, $from) ?? throw new \LogicException('The encounter was checked');
            $target = $this->encounterRow($pid, $onto) ?? throw new \LogicException('The encounter was checked');
            $forms = QueryUtils::fetchRecords('SELECT * FROM `forms` WHERE `pid` = ? AND `encounter` = ?', [$pid, $from]);
            $saved = [
                'pid' => $pid,
                'encounter' => $from,
                'into' => $onto,
                'form_encounter' => [$source],
                'forms' => $forms,
                'form_misc_billing_options' => QueryUtils::fetchRecords(
                    'SELECT m.* FROM `forms` AS f JOIN `form_misc_billing_options` AS m ON m.`id` = f.`form_id`'
                    . " WHERE f.`pid` = ? AND f.`encounter` = ? AND f.`formdir` = 'misc_billing_options'",
                    [$pid, $from]
                ),
                'billing' => QueryUtils::fetchRecords('SELECT * FROM `billing` WHERE `pid` = ? AND `encounter` = ?', [$pid, $from]),
                'gifford_charge_line_ids' => QueryUtils::fetchTableColumn(
                    'SELECT `id` FROM `gifford_charge_line` WHERE `pid` = ? AND `encounter` = ?',
                    'id',
                    [$pid, $from]
                ),
                'gifford_measure_line_ids' => QueryUtils::fetchTableColumn(
                    'SELECT `line_id` FROM `gifford_measure` WHERE `pid` = ? AND `encounter` = ?',
                    'line_id',
                    [$pid, $from]
                ),
                'into_ordering_provider_id' => self::int($target['ordering_provider_id'] ?? null),
            ];

            // A diagnosis both encounters have stays behind, switched off; the charges that
            // point to it find the one already there.
            QueryUtils::sqlStatementThrowException(
                "UPDATE `billing` AS b JOIN `billing` AS t ON t.`pid` = b.`pid` AND t.`encounter` = ? AND t.`code_type` = 'ICD10'"
                . ' AND t.`activity` = 1 AND t.`code` = b.`code`'
                . " SET b.`activity` = 0 WHERE b.`pid` = ? AND b.`encounter` = ? AND b.`code_type` = 'ICD10' AND b.`activity` = 1",
                [$onto, $pid, $from]
            );
            QueryUtils::sqlStatementThrowException(
                'UPDATE `billing` SET `encounter` = ? WHERE `pid` = ? AND `encounter` = ? AND `activity` = 1',
                [$onto, $pid, $from]
            );
            QueryUtils::sqlStatementThrowException(
                'UPDATE `gifford_charge_line` SET `encounter` = ? WHERE `pid` = ? AND `encounter` = ?',
                [$onto, $pid, $from]
            );
            QueryUtils::sqlStatementThrowException(
                'UPDATE `gifford_measure` SET `encounter` = ? WHERE `pid` = ? AND `encounter` = ?',
                [$onto, $pid, $from]
            );
            // Act 111: this visit's claim named its ordering provider on the service lines.
            // The lines still do once the encounter they are on names its own.
            if (self::int($source['ordering_provider_id'] ?? null) > 0) {
                $this->site->orderingProviderFromReferrer($pid, $onto);
            }
            foreach ($forms as $form) {
                if (($form['formdir'] ?? null) === 'misc_billing_options') {
                    QueryUtils::sqlStatementThrowException(
                        'DELETE FROM `form_misc_billing_options` WHERE `id` = ? AND `pid` = ? AND `encounter` = ?',
                        [self::int($form['form_id'] ?? null), $pid, $from]
                    );
                }
            }
            QueryUtils::sqlStatementThrowException('DELETE FROM `forms` WHERE `pid` = ? AND `encounter` = ?', [$pid, $from]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `form_encounter` WHERE `pid` = ? AND `encounter` = ?', [$pid, $from]);

            return $saved;
        });
    }

    /**
     * The patient's encounter, when there is exactly one row for it.
     *
     * @return ?array<mixed> with the uuid as hex
     */
    private function encounterRow(int $pid, int $encounter): ?array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT e.*, HEX(e.`uuid`) AS `uuid` FROM `form_encounter` AS e WHERE e.`pid` = ? AND e.`encounter` = ?',
            [$pid, $encounter]
        );

        return count($rows) === 1 ? $rows[0] : null;
    }

    /**
     * What the encounter's Misc Billing Options form says; null when it has none.
     *
     * @return ?array<mixed>
     */
    private function billingOptions(int $pid, int $encounter): ?array
    {
        $row = QueryUtils::querySingleRow(
            'SELECT m.* FROM `forms` AS f JOIN `form_misc_billing_options` AS m ON m.`id` = f.`form_id`'
            . " WHERE f.`pid` = ? AND f.`encounter` = ? AND f.`formdir` = 'misc_billing_options' AND f.`deleted` = 0"
            . ' ORDER BY f.`id` LIMIT 1',
            [$pid, $encounter]
        );
        if (!is_array($row)) {
            return null;
        }

        return array_diff_key($row, array_flip(self::FORM_IDENTITY));
    }

    /**
     * The insurance companies of the patient's policies in effect that day.
     *
     * @return list<int>
     */
    private function payersOn(int $pid, \DateTimeImmutable $day): array
    {
        $date = $day->format('Y-m-d');
        $companies = [];
        foreach (self::POLICY_TYPES as $type) {
            $provider = QueryUtils::fetchSingleValue(
                'SELECT `provider` FROM `insurance_data` WHERE `pid` = ? AND `type` = ?'
                . ' AND (`date` IS NULL OR `date` <= ?) AND (`date_end` IS NULL OR `date_end` >= ?)'
                . ' ORDER BY `date` DESC LIMIT 1',
                'provider',
                [$pid, $type, $date, $date]
            );
            if (self::int($provider) > 0) {
                $companies[] = self::int($provider);
            }
        }

        return $companies;
    }

    private function npiOf(int $userId): string
    {
        return trim(self::text(QueryUtils::fetchSingleValue('SELECT `npi` FROM `users` WHERE `id` = ?', 'npi', [$userId])));
    }

    /**
     * @param list<int> $binds
     */
    private function count(string $sql, array $binds): int
    {
        return self::int(QueryUtils::fetchSingleValue($sql, 'n', $binds));
    }

    /** form_encounter.pos_code as the file's two digits. */
    private static function place(mixed $pos): ?string
    {
        return is_numeric($pos) ? sprintf('%02d', (int) $pos) : null;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
