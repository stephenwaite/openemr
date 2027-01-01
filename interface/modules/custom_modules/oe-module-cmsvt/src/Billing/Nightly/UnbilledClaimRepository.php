<?php

/**
 * Reads a site's unbilled claims. It changes nothing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\Customizations\Billing\Nightly;

use OpenEMR\Common\Database\QueryUtils;

final readonly class UnbilledClaimRepository
{
    private const PROCEDURES = ['CPT4', 'HCPCS'];

    /**
     * The visits with an unbilled line: what the Billing Manager lists as Unbilled. A billed
     * line whose process is 3 failed, so it counts as unbilled there and here.
     */
    private const UNBILLED_LINE = "(l.`billed` = 0 OR l.`billed` IS NULL OR (l.`billed` = 1 AND l.`bill_process` = 3))";

    private const UNBILLED_VISITS = "SELECT DISTINCT l.`pid`, l.`encounter` FROM `billing` l"
        . " JOIN `form_encounter` v ON v.`pid` = l.`pid` AND v.`encounter` = l.`encounter`"
        . " WHERE l.`activity` = 1 AND " . self::UNBILLED_LINE . " AND (? = '' OR DATE(v.`date`) <= ?)";

    /**
     * @param string $through last date of service, Y-m-d; '' for all
     * @return list<UnbilledClaim> by date of service
     */
    public function all(string $through = ''): array
    {
        $rows = QueryUtils::fetchRecords(
            "SELECT l.`pid`, l.`encounter`, DATE(fe.`date`) AS day, fe.`last_level_closed`, l.`code_type`, l.`code`,"
            . " l.`justify`, l.`fee`, l.`authorized`, IF(" . self::UNBILLED_LINE . ", 0, 1) AS sent"
            . " FROM `billing` l"
            . " JOIN (" . self::UNBILLED_VISITS . ") u ON u.`pid` = l.`pid` AND u.`encounter` = l.`encounter`"
            . " JOIN `form_encounter` fe ON fe.`pid` = l.`pid` AND fe.`encounter` = l.`encounter`"
            . " WHERE l.`activity` = 1"
            . " ORDER BY fe.`date`, l.`pid`, l.`encounter`, l.`id`",
            [$through, $through]
        );
        $visits = [];
        foreach ($rows as $row) {
            $visits[self::int($row, 'pid') . '-' . self::int($row, 'encounter')][] = $row;
        }
        if ($visits === []) {
            return [];
        }

        $policies = $this->policies($through);
        $sent = $this->sentBefore($through);
        $claims = [];
        foreach ($visits as $key => $lines) {
            $claims[] = $this->claim($lines, $policies[self::int($lines[0], 'pid')] ?? [], isset($sent[$key]));
        }

        return $claims;
    }

    /**
     * @param non-empty-list<array<mixed>> $lines the visit's active lines
     * @param list<Policy> $policies the patient's
     */
    private function claim(array $lines, array $policies, bool $sentBefore): UnbilledClaim
    {
        $codes = [];
        $diagnoses = [];
        $charges = 0.0;
        $authorized = true;
        $justified = true;
        $partBilled = false;
        foreach ($lines as $line) {
            $authorized = $authorized && self::int($line, 'authorized') === 1;
            $type = self::string($line, 'code_type');
            if (str_starts_with($type, 'ICD')) {
                $diagnoses[] = self::string($line, 'code');
            }
            if (!in_array($type, self::PROCEDURES, true)) {
                continue;
            }
            $codes[] = self::string($line, 'code');
            $charges += is_numeric($line['fee'] ?? null) ? (float) $line['fee'] : 0.0;
            $justified = $justified && trim(self::string($line, 'justify'), " :") !== '';
            $partBilled = $partBilled || self::int($line, 'sent') === 1;
        }
        $day = self::string($lines[0], 'day');
        $levelClosed = self::int($lines[0], 'last_level_closed');
        $inEffect = PayerOrder::inEffect($policies, $day);

        return new UnbilledClaim(
            pid: self::int($lines[0], 'pid'),
            encounter: self::int($lines[0], 'encounter'),
            day: $day,
            codes: $codes,
            diagnoses: $diagnoses,
            charges: $charges,
            levelClosed: $levelClosed,
            insured: $inEffect !== [],
            payer: PayerOrder::next($inEffect, $levelClosed),
            sentBefore: $sentBefore,
            partBilled: $partBilled,
            authorized: $authorized,
            justified: $justified,
        );
    }

    /**
     * @return array<int, list<Policy>> by patient
     */
    private function policies(string $through): array
    {
        $rows = QueryUtils::fetchRecords(
            "SELECT i.`id`, i.`pid`, i.`type`, i.`provider`, i.`date`, i.`date_end`, ic.`name`, x.`id` AS partner_id, x.`name` AS partner_name"
            . " FROM `insurance_data` i"
            . " JOIN (SELECT DISTINCT uv.`pid` FROM (" . self::UNBILLED_VISITS . ") uv) u ON u.`pid` = i.`pid`"
            . " LEFT JOIN `insurance_companies` ic ON ic.`id` = i.`provider`"
            . " LEFT JOIN `x12_partners` x ON x.`id` = ic.`x12_default_partner_id`",
            [$through, $through]
        );
        $policies = [];
        foreach ($rows as $row) {
            $policies[self::int($row, 'pid')][] = new Policy(
                id: self::int($row, 'id'),
                type: self::string($row, 'type'),
                companyId: self::int($row, 'provider'),
                start: self::string($row, 'date'),
                end: self::string($row, 'date_end'),
                companyName: self::string($row, 'name'),
                partnerId: self::int($row, 'partner_id'),
                partnerName: self::string($row, 'partner_name'),
            );
        }

        return $policies;
    }

    /**
     * The visits a claim was made for. Status 1 is a claim that was reopened or never made.
     *
     * @return array<string, true> UnbilledClaim::key() => true
     */
    private function sentBefore(string $through): array
    {
        $rows = QueryUtils::fetchRecords(
            "SELECT DISTINCT c.`patient_id`, c.`encounter_id` FROM `claims` c"
            . " JOIN (" . self::UNBILLED_VISITS . ") u ON u.`pid` = c.`patient_id` AND u.`encounter` = c.`encounter_id`"
            . " WHERE c.`status` > 1",
            [$through, $through]
        );
        $sent = [];
        foreach ($rows as $row) {
            $sent[self::int($row, 'patient_id') . '-' . self::int($row, 'encounter_id')] = true;
        }

        return $sent;
    }

    /**
     * @param array<mixed> $row
     */
    private static function int(array $row, string $column): int
    {
        $value = $row[$column] ?? null;

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @param array<mixed> $row
     */
    private static function string(array $row, string $column): string
    {
        $value = $row[$column] ?? null;

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
