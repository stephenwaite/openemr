<?php

/**
 * What became of a posted charge on the site: its fee sheet line and the claim it went on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Post;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Measure\MeasureRules;
use OpenEMR\Common\Database\QueryUtils;

final readonly class PostedCharges
{
    /**
     * The fee sheet line, or null when it is gone or a person deleted it (activity 0).
     *
     * @return ?array{billed: bool, bill_date: string, pid: int, encounter: int}
     */
    public function activeLine(int $billingId): ?array
    {
        $row = QueryUtils::querySingleRow(
            'SELECT `billed`, `bill_date`, `pid`, `encounter`, `activity` FROM `billing` WHERE `id` = ?',
            [$billingId]
        );
        if (!is_array($row) || (int) self::scalar($row['activity'] ?? null) !== 1) {
            return null;
        }

        return [
            'billed' => (int) self::scalar($row['billed'] ?? null) === 1,
            'bill_date' => substr(self::scalar($row['bill_date'] ?? null), 0, 10),
            'pid' => (int) self::scalar($row['pid'] ?? null),
            'encounter' => (int) self::scalar($row['encounter'] ?? null),
        ];
    }

    /**
     * The payer the encounter's newest billed claim went to, and its claim number from the
     * payer's 835 (ar_activity.payer_claim_number), '' when none is on file.
     *
     * @return array{payer: string, medicare: bool, claim_number: string}
     */
    public function lastClaim(int $pid, int $encounter): array
    {
        $claim = QueryUtils::querySingleRow(
            'SELECT c.`payer_type`, i.`name`, i.`ins_type_code` FROM `claims` AS c'
            . ' LEFT JOIN `insurance_companies` AS i ON i.`id` = c.`payer_id`'
            . ' WHERE c.`patient_id` = ? AND c.`encounter_id` = ? AND c.`status` > 1 AND c.`payer_id` > 0'
            . ' ORDER BY c.`version` DESC LIMIT 1',
            [$pid, $encounter]
        );
        if (!is_array($claim)) {
            return ['payer' => 'the payer', 'medicare' => false, 'claim_number' => ''];
        }
        $number = QueryUtils::fetchSingleValue(
            'SELECT `payer_claim_number` FROM `ar_activity` WHERE `pid` = ? AND `encounter` = ? AND `payer_type` = ?'
            . " AND `payer_claim_number` IS NOT NULL AND `payer_claim_number` != '' AND `deleted` IS NULL"
            . ' ORDER BY `post_time` DESC, `sequence_no` DESC LIMIT 1',
            'payer_claim_number',
            [$pid, $encounter, (int) self::scalar($claim['payer_type'] ?? null)]
        );

        $name = trim(self::scalar($claim['name'] ?? null));
        return [
            'payer' => $name === '' ? 'the payer' : $name,
            'medicare' => (int) self::scalar($claim['ins_type_code'] ?? null) === MeasureRules::MEDICARE_TYPE,
            'claim_number' => trim(self::scalar($number)),
        ];
    }

    private static function scalar(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }
}
