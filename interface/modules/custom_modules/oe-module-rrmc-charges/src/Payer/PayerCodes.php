<?php

/**
 * RRMC's payer codes and the insurance companies they stand for
 * (cmsvt_hospfile), for the payer code page. Step 3 reads the same table
 * through Lookup\HospFilePayerDirectory.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\RrmcCharges\Payer;

use Cmsvt\OpenEMR\Modules\RrmcCharges\Account\LegacyCode;
use OpenEMR\Common\Database\QueryUtils;

final class PayerCodes
{
    private const NOTE_LENGTH = 18;

    /**
     * @return list<PayerCode> by RRMC code
     */
    public function all(): array
    {
        $rows = [];
        $sql = 'SELECT h.`hospkey`, h.`insurancekey`, h.`insurancename`, c.`name`, c.`inactive`'
            . ' FROM `cmsvt_hospfile` h'
            . " LEFT JOIN `insurance_companies` c ON h.`insurancekey` REGEXP '^[0-9]+$' AND c.`id` = CAST(h.`insurancekey` AS UNSIGNED)"
            . ' ORDER BY h.`hospkey`';
        foreach (QueryUtils::fetchRecords($sql) as $row) {
            $name = $row['name'] ?? null;
            $rows[] = new PayerCode(
                self::text($row['hospkey'] ?? null),
                self::text($row['insurancekey'] ?? null),
                is_string($name) ? $name : null,
                is_numeric($row['inactive'] ?? null) && (int) $row['inactive'] === 1,
                self::text($row['insurancename'] ?? null),
            );
        }
        return $rows;
    }

    /**
     * @return list<array{id: int, name: string}> the companies that can be chosen, by name
     */
    public function companies(): array
    {
        $companies = [];
        foreach (QueryUtils::fetchRecords('SELECT `id`, `name` FROM `insurance_companies` WHERE `inactive` = 0 ORDER BY `name`, `id`') as $row) {
            if (is_numeric($row['id'] ?? null) && (int) $row['id'] > 0) {
                $companies[] = ['id' => (int) $row['id'], 'name' => self::text($row['name'] ?? null)];
            }
        }
        return $companies;
    }

    public function companyExists(int $companyId): bool
    {
        return QueryUtils::querySingleRow('SELECT `id` FROM `insurance_companies` WHERE `id` = ? LIMIT 1', [$companyId], false) !== false;
    }

    /**
     * Adds the code or gives it another company. The company is stored the
     * way step 3's rules read it: its id, zero-filled to three.
     */
    public function save(string $rrmcCode, int $companyId): void
    {
        $company = QueryUtils::querySingleRow('SELECT `name` FROM `insurance_companies` WHERE `id` = ? LIMIT 1', [$companyId], false);
        $name = is_array($company) ? self::text($company['name'] ?? null) : '';
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `cmsvt_hospfile` (`hospkey`, `insurancekey`, `insurancename`) VALUES (?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE `insurancekey` = VALUES(`insurancekey`), `insurancename` = VALUES(`insurancename`)',
            [$rrmcCode, LegacyCode::forId($companyId), substr($name, 0, self::NOTE_LENGTH)]
        );
    }

    public function remove(string $rrmcCode): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `cmsvt_hospfile` WHERE `hospkey` = ?', [$rrmcCode]);
    }

    /**
     * @param array<int|string, int> $seen RRMC code => times step 3 could not place it
     * @return array<int|string, int> those with no row now
     */
    public function stillUnmapped(array $seen): array
    {
        $mapped = [];
        foreach (QueryUtils::fetchRecords('SELECT `hospkey` FROM `cmsvt_hospfile`') as $row) {
            $mapped[self::text($row['hospkey'] ?? null)] = true;
        }
        return array_diff_key($seen, $mapped);
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
