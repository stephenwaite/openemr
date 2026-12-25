<?php

/**
 * Gifford payers whose member is always the patient: Medicare, Medicaid, the Medicare
 * Advantage plans, Martin's Point and every MVP product. Each gives the patient a member id
 * of their own, and their claims must name the patient as the subscriber (2000B SBR02 = 18,
 * no 2000C patient loop): MVP rejects anything else ("INDIVIDUAL RELATIONSHIP CODE (LOOP
 * 2000B, SBR02) MUST EQUAL SELF") and Healthspring rejects the patient loop. Gifford's
 * registration sometimes names the spouse as the subscriber on these plans; the import
 * takes the patient as the subscriber whatever insN_relate says.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Parse;

final readonly class MemberIsPatientPayers
{
    /**
     * Supplement plans (AARP, HUMANASUP, HEALTHSPR) are not here: not known to refuse a
     * subscriber who is not the patient.
     */
    private const MNEMONICS = [
        // Medicare
        'MCR-AB', 'RAILROAD',
        // Medicaid
        'MCDVT', 'GENMCD', 'MCDMA', 'FIDELISMCD', 'CDPHPMCD',
        // Medicare Advantage
        'AARPMCRCOM', 'AARPMCRADV', 'AETNAMCR', 'CIGNAMCR', 'CIGHLTHS', 'GENMCRADV',
        'HUMANAMCR', 'HUMANAGOLD', 'FIDELSMCRA', 'TUFTMCRADV', 'UHCMCRADV', 'UHCMCRAPPO',
        'UHCMCRDIR', 'CDPHMCRPPO', 'CDPHPMCR', 'HORIZONMCR', 'WELLCARHMO', 'WELLCARPPO',
        // Martin's Point
        'TUFTUSFAM',
        // MVP, every product
        'MVPASO', 'MVPGOLD', 'MVPHMOPOS', 'MVPNYHEX', 'MVPPPO', 'MVPSECURE', 'MVPVTHEX', 'MVPWELLSEL',
    ];

    public static function covers(string $mnemonic): bool
    {
        return in_array(strtoupper(trim($mnemonic)), self::MNEMONICS, true);
    }

    /**
     * @return list<string>
     */
    public static function mnemonics(): array
    {
        return self::MNEMONICS;
    }
}
