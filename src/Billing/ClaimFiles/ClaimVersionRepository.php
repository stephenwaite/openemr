<?php

/**
 * Reads an encounter's patient and claim history
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026-2027 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\ClaimFiles;

use OpenEMR\Common\Database\QueryUtils;

class ClaimVersionRepository
{
    /**
     * @return ?ClaimId null when there is no such encounter
     */
    public function claimId(int $encounter): ?ClaimId
    {
        $pid = QueryUtils::fetchSingleValue('SELECT pid FROM form_encounter WHERE encounter = ? LIMIT 1', 'pid', [$encounter]);

        return is_numeric($pid) ? new ClaimId((int) $pid, $encounter) : null;
    }

    /**
     * @return list<ClaimVersion> oldest first
     */
    public function versions(ClaimId $claimId): array
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                c.version,
                c.status,
                c.payer_type,
                c.bill_time,
                c.process_time,
                c.process_file,
                c.target,
                ic.name AS payer_name
            FROM claims AS c
            LEFT JOIN insurance_companies AS ic ON c.payer_id = ic.id
            WHERE c.patient_id = ? AND c.encounter_id = ?
            ORDER BY c.version
            SQL,
            [$claimId->pid, $claimId->encounter]
        );

        $versions = [];
        foreach ($rows as $row) {
            $versions[] = new ClaimVersion(
                self::number($row, 'version'),
                self::number($row, 'status'),
                self::number($row, 'payer_type'),
                self::text($row, 'payer_name'),
                self::text($row, 'bill_time'),
                self::text($row, 'process_time'),
                self::text($row, 'process_file'),
                self::text($row, 'target'),
            );
        }
        return $versions;
    }

    /**
     * @param array<mixed> $row
     */
    private static function number(array $row, string $column): int
    {
        $value = $row[$column] ?? 0;
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @param array<mixed> $row
     */
    private static function text(array $row, string $column): string
    {
        $value = $row[$column] ?? '';
        return is_scalar($value) ? (string) $value : '';
    }
}
