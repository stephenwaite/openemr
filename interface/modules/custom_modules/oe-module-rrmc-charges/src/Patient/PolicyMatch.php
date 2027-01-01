<?php

/**
 * Is the policy step 3 would save the one the patient already has?
 *
 * The 7.0.2 module saved policy and group numbers as the charge file sent
 * them, padded with spaces to the field's width, and a blank group number as
 * spaces. Step 3 now brings them trimmed, so the two are compared without the
 * spaces at their ends: padding is not a change of insurance. Compared as
 * exact text, every policy saved by 7.0.2 with a group number looked changed,
 * and was refused (same start date) or ended and saved again.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\RrmcCharges\Patient;

final class PolicyMatch
{
    /**
     * @param array<mixed> $current the policy on file (an insurance_data row)
     */
    public static function same(array $current, int $companyId, string $policyNumber, string $groupNumber): bool
    {
        return self::text($current['provider'] ?? null) === (string) $companyId
            && self::text($current['policy_number'] ?? null) === trim($policyNumber)
            && self::text($current['group_number'] ?? null) === trim($groupNumber);
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
