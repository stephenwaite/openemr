<?php

/**
 * The Secondary Medicare Type (insurance_data.policy_type) of a Medicare policy that is not the
 * patient's primary. The 837P sends it as SBR05 whenever Medicare is on a claim but not
 * primary, and a claim without it is refused (Tricare 277CA A3:23: "2320 SBR Segment Has Data
 * Element Errors ... Conditional Required Data Element Missing ... MB"). Chosen from the
 * primary payer as the cms claims (npi5379) choose it: the cause of an accident first, then
 * the primary's claim filing indicator, and working aged (12) for any other primary.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Post;

final readonly class SecondaryMedicareType
{
    /** Medicare Part B's claim filing indicator (insurance_type_codes.claim_type). */
    public const MEDICARE = 'MB';

    public static function isMedicare(string $claimType): bool
    {
        return strtoupper(trim($claimType)) === self::MEDICARE;
    }

    /**
     * @param string $primaryClaimType the primary payer's claim filing indicator; '' with none
     * @param ?AccidentOptions $accident the visit's accident, null when it is not one
     */
    public static function behind(string $primaryClaimType, ?AccidentOptions $accident): string
    {
        if ($accident?->employmentRelated === true) {
            return '15';
        }
        if ($accident?->autoAccident === true) {
            return '14';
        }

        return match (strtoupper(trim($primaryClaimType))) {
            // Tricare and ChampVA (CH), other federal programs: Public Health Service or other federal agency
            'CH', 'OF' => '16',
            'VA' => '42',
            'WC' => '15',
            'AM' => '14',
            'LI', 'LM' => '47',
            // Working aged beneficiary or spouse with an employer group health plan
            default => '12',
        };
    }
}
