<?php

/**
 * Gifford's catch-all payers: a mnemonic that stands for "some commercial plan" or "some
 * work comp carrier", sent with a member id and no name or address of the real payer. No
 * claim can be built from one, so a visit that names one is held until a person chooses the
 * patient's insurance company for that policy (Payer\PatientPayers).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Post;

final readonly class GenericPayers
{
    /** The start of the problem a generic payer holds a line with. */
    public const PREFIX = 'generic payer:';

    /**
     * GENBCBS is not here: the practice bills it to the local Blue plan.
     */
    private const MNEMONICS = ['GENCOMM', 'GENWORKCOM', 'GENMCD', 'GENMCRADV'];

    /**
     * The catch-all commercial payer behind Medicare: taken as a Medigap plan, which Medicare
     * crosses the claim over to. It posts under the company the mnemonic is mapped to, which
     * has no address, so the patient's balance waits for it, and the 837 to Medicare leaves it
     * out (Billing\GiffordClaimRules::sendsOtherPayer). Medicare's 835 names the plan it
     * crossed the claim to.
     */
    private const CROSSOVER_MNEMONIC = 'GENCOMM';

    public static function holds(string $mnemonic): bool
    {
        return in_array(strtoupper(trim($mnemonic)), self::MNEMONICS, true);
    }

    /**
     * Whether this policy posts without a person choosing its company: the catch-all
     * commercial payer ranked after a Medicare primary.
     */
    public static function crossesOver(string $mnemonic, int $rank, bool $primaryIsMedicare): bool
    {
        return $primaryIsMedicare && $rank > 1 && strtoupper(trim($mnemonic)) === self::CROSSOVER_MNEMONIC;
    }

    /**
     * The problem a line of a visit with this payer is held with.
     */
    public static function problem(string $mnemonic, string $name): string
    {
        return sprintf(
            '%s %s (%s) does not say who the payer is; choose the patient\'s insurance company for it on Fees > Gifford Charges, or skip the line',
            self::PREFIX,
            strtoupper(trim($mnemonic)),
            $name
        );
    }
}
