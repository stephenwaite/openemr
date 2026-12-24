<?php

/**
 * The line item control numbers a payer returned for a claim (REF*6R): the billing.id of
 * each line as the 837 sent it. They say which patient and encounter the payer answered,
 * apart from the claim id.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\EraPosting;

use OpenEMR\Common\Database\QueryUtils;

final class LineControlNumbers
{
    /** LX01, the 837's line counter, is at most three digits. */
    private const HIGHEST_LINE_COUNTER = 999;

    /**
     * The normalized billing-id candidates above 999 from parsed ERA data or a caller's list.
     *
     * @param mixed $out parsed claim or raw line control values
     * @return list<int>
     */
    public static function fromEra(mixed $out): array
    {
        if (!is_array($out)) {
            return [];
        }
        $numbers = [];
        $listed = $out['line_control_numbers'] ?? [];
        foreach (is_array($listed) ? $listed : [] as $number) {
            $normalized = self::normalize($number);
            if ($normalized !== null) {
                $numbers[] = $normalized;
            }
        }
        $lines = $out['svc'] ?? [];
        foreach (is_array($lines) ? $lines : [] as $line) {
            $number = is_array($line) ? ($line['line_ctrl'] ?? null) : null;
            $normalized = self::normalize($number);
            if ($normalized !== null) {
                $numbers[] = $normalized;
            }
        }
        return array_values(array_unique($numbers));
    }

    /**
     * Normalize an ERA REF*6R candidate that can name a billing row, excluding LX01 counters.
     */
    public static function normalize(mixed $number): ?int
    {
        if (is_int($number)) {
            return $number > self::HIGHEST_LINE_COUNTER ? $number : null;
        }
        if (!is_string($number) || $number === '' || !ctype_digit($number)) {
            return null;
        }
        $number = ltrim($number, '0');
        if ($number === '') {
            return null;
        }
        $integer = filter_var($number, FILTER_VALIDATE_INT);
        return is_int($integer) && $integer > self::HIGHEST_LINE_COUNTER ? $integer : null;
    }

    /**
     * Whether a line of the claim payment is a charge of another patient or encounter than
     * the one the claim id named.
     *
     * A payer may return a number of its own, above all for a claim sent before OpenEMR sent
     * line control numbers, and it can happen to be some unrelated charge's billing.id. So a
     * number counts only when the charge it names has the line's procedure code and the
     * claim's date of service. Numbers that are not charges here decide nothing. Neither do
     * the numbers 1 to 999: a payer may return the claim's line counter, LX01, which runs
     * from 1 and is some early patient's billing.id.
     */
    public static function nameAnotherClaim(ClaimPayment $claim, int $pid, int $encounter): bool
    {
        $codes = [];
        foreach ($claim->serviceLines as $line) {
            $number = self::normalize($line->lineControlNumber);
            if ($number !== null) {
                $codes[$number][] = strtoupper($line->code);
            }
        }
        if ($codes === []) {
            return false;
        }
        $rows = QueryUtils::fetchRecords(
            'SELECT b.id, b.pid, b.encounter, b.code, e.date FROM billing AS b '
                . 'JOIN form_encounter AS e ON e.pid = b.pid AND e.encounter = b.encounter '
                . 'WHERE b.id IN (' . implode(', ', array_fill(0, count($codes), '?')) . ')',
            array_keys($codes)
        );
        $serviceDay = $claim->serviceDay();
        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            $rowPid = $row['pid'] ?? null;
            $rowEncounter = $row['encounter'] ?? null;
            $code = $row['code'] ?? null;
            $date = $row['date'] ?? null;
            if (!is_numeric($id) || !is_numeric($rowPid) || !is_numeric($rowEncounter) || !is_string($code)) {
                continue;
            }
            if ((int) $rowPid === $pid && (int) $rowEncounter === $encounter) {
                continue;
            }
            // Without a date of service in the ERA the code alone decides.
            $sameDay = $serviceDay === '' || (is_string($date) && substr($date, 0, 10) === $serviceDay);
            if ($sameDay && in_array(strtoupper($code), $codes[(int) $id] ?? [], true)) {
                return true;
            }
        }
        return false;
    }
}
