<?php

/**
 * The insurance company a person chose for a patient's policy that Gifford sends under a
 * generic payer (Post\GenericPayers), by patient, mnemonic and member id. The choice is
 * made once on Fees > Gifford Charges and used for every later visit with that policy.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Payer;

use OpenEMR\Common\Database\QueryUtils;

final readonly class PatientPayers
{
    /**
     * The company chosen for the policy, or null when none was, or the one chosen is no
     * longer on file.
     */
    public function find(string $mrn, string $mnemonic, string $memberId): ?int
    {
        $id = QueryUtils::fetchSingleValue(
            'SELECT p.`insurance_company_id` FROM `gifford_patient_payer` AS p'
            . ' JOIN `insurance_companies` AS c ON c.`id` = p.`insurance_company_id`'
            . ' WHERE p.`mrn` = ? AND p.`mnemonic` = ? AND p.`member_id` = ?',
            'insurance_company_id',
            [$mrn, strtoupper(trim($mnemonic)), $memberId]
        );

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * Record the choice, replacing an earlier one for the same policy.
     */
    public function choose(string $mrn, string $mnemonic, string $memberId, int $insuranceCompanyId, int $userId, \DateTimeImmutable $at): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `gifford_patient_payer` (`mrn`, `mnemonic`, `member_id`, `insurance_company_id`, `chosen_by`, `chosen_at`)'
            . ' VALUES (?, ?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE `insurance_company_id` = VALUES(`insurance_company_id`), `chosen_by` = VALUES(`chosen_by`),'
            . ' `chosen_at` = VALUES(`chosen_at`)',
            [$mrn, strtoupper(trim($mnemonic)), $memberId, $insuranceCompanyId, $userId, $at->format('Y-m-d H:i:s')]
        );
    }
}
