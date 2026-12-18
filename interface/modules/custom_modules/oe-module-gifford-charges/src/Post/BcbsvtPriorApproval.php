<?php

/**
 * Blue Cross Blue Shield of Vermont's prior approval list for outpatient imaging: a charge
 * on it, for a BCBSVT member seen as a hospital outpatient, needs an authorization number
 * on the claim. One that comes without a number is held for a person to ask Gifford.
 *
 * The rule and the codes are those of the check the practice runs on its other hospital's
 * charges (pas002 in the cms repo): update both together when BCBSVT changes its list.
 *
 * Vermont's Act 111 takes prior approval off what primary care orders, and BCBSVT tells
 * such a claim by the ordering provider on its service lines. So a claim for a code on the
 * list that goes without a number names the ordering provider there (loop 2420E, NM1*DK),
 * as the practice's claims for its other hospital do (npi5r037 in the cms repo).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Post;

final readonly class BcbsvtPriorApproval
{
    /** The start of the problem a missing authorization number holds a line with. */
    public const PREFIX = 'prior approval:';

    /** Gifford's mnemonics for BCBSVT's plans all start with this (BCBSVT, BCBSVTFED, BCBSVTADV...). */
    private const MNEMONIC_PREFIX = 'BCBSVT';

    /**
     * BCBSVT's Medicare Advantage plan, the one BCBSVT mnemonic Act 111 is not sent the
     * ordering provider for (the practice's paycode 074, where the rest are 002).
     */
    private const MEDICARE_ADVANTAGE = 'BCBSVTADV';

    /** Outpatient hospital: the only place of service the list is checked for. */
    private const OUTPATIENT = '22';

    /**
     * Member id prefixes of plans that ask for no prior approval: FVT is the State of
     * Vermont Total Choice Plan.
     */
    private const EXEMPT_MEMBER_PREFIXES = ['FVT'];

    private const CODES = [
        // CT colonography
        '74261', '74262', '74263',
        // CT
        '70450', '70460', '70470', '70480', '70481', '70482', '70486', '70487', '70488',
        '70490', '70491', '70492', '71250', '71260', '71270', '71271', '72125', '72126',
        '72127', '72128', '72129', '72130', '72131', '72132', '72133', '72192', '72193',
        '72194', '73200', '73201', '73202', '73700', '73701', '73702', '74150', '74160',
        '74170', '74176', '74177', '74178', '75571', '75572', '75573', '77078',
        // MRI
        '70336', '70540', '70542', '70543', '70551', '70552', '70553', '70554', '70555',
        '71550', '71551', '71552', '72141', '72142', '72146', '72147', '72148', '72149',
        '72156', '72157', '72158', '72195', '72196', '72197', '73218', '73219', '73220',
        '73221', '73222', '73223', '73718', '73719', '73720', '73721', '73722', '73723',
        '74181', '74182', '74183', '74712', '74713', '75557', '75559', '75561', '75563',
        '75565', '76390', '76391', '77046', '77047', '77048', '77049', '77084',
        // PET
        '78459', '78491', '78429', '78430', '78431', '78432', '78433', '78434', '78492',
        '78608', '78609', '78811', '78812', '78813', '78814', '78815', '78816',
        // SPECT
        '78803', '78830', '78831', '78832',
        // Scintimammography and other gamma imaging
        '78195', '78800', '78801', '78802', '78804', 'S8080',
        // Cardiac blood pool imaging
        '78472', '78473', '78481', '78483', '78494',
        // CT angiography
        '70496', '70498', '71275', '72191', '73206', '73706', '74174', '74175', '75574',
        '75635',
        // MR angiography
        '70544', '70545', '70546', '70547', '70548', '70549', '71555', '72159', '72198',
        '73225', '73725', '74185',
    ];

    /**
     * Whether this charge needs an authorization number on its claim.
     *
     * @param string $primaryMnemonic Gifford's mnemonic for the visit's primary payer, '' when it has none
     * @param string $memberId the member id of that policy
     * @param ?string $placeOfService the two-digit code, or null when the file has none
     */
    public static function applies(string $primaryMnemonic, string $memberId, ?string $placeOfService, string $code): bool
    {
        if ($placeOfService !== self::OUTPATIENT || !self::isBcbsvt($primaryMnemonic)) {
            return false;
        }
        $memberId = strtoupper(trim($memberId));
        foreach (self::EXEMPT_MEMBER_PREFIXES as $prefix) {
            if (str_starts_with($memberId, $prefix)) {
                return false;
            }
        }

        return self::onList($code);
    }

    /**
     * Whether a claim for this charge that goes without an authorization number names the
     * ordering provider on its service lines. Whatever the place of service and the
     * member's plan, as on the practice's claims for its other hospital.
     *
     * @param string $primaryMnemonic Gifford's mnemonic for the visit's primary payer, '' when it has none
     */
    public static function namesOrderingProvider(string $primaryMnemonic, string $code): bool
    {
        return self::isBcbsvt($primaryMnemonic)
            && strtoupper(trim($primaryMnemonic)) !== self::MEDICARE_ADVANTAGE
            && self::onList($code);
    }

    /**
     * The problem a line that needs a number and has none is held with.
     *
     * @param string $primaryMnemonic Gifford's mnemonic for the visit's primary payer
     */
    public static function problem(string $primaryMnemonic, string $codeType, string $code): string
    {
        return sprintf(
            '%s BCBSVT asks for prior approval of %s %s for an outpatient and the visit has no authorization number; %s',
            self::PREFIX,
            $codeType,
            strtoupper(trim($code)),
            self::namesOrderingProvider($primaryMnemonic, $code)
                ? 'when primary care ordered it Vermont\'s Act 111 asks for none: post it anyway and the claim names the'
                    . ' ordering provider on the line. Otherwise ask Gifford for the number, post it anyway and put the'
                    . ' number on the encounter\'s Misc Billing Options, or skip it'
                : 'ask Gifford for it, then post it anyway and put the number on the encounter\'s Misc Billing Options,'
                    . ' or skip it'
        );
    }

    private static function isBcbsvt(string $mnemonic): bool
    {
        return str_starts_with(strtoupper(trim($mnemonic)), self::MNEMONIC_PREFIX);
    }

    private static function onList(string $code): bool
    {
        return in_array(strtoupper(trim($code)), self::CODES, true);
    }
}
