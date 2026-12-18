<?php

/**
 * VA Community Care pays for a visit the VA authorized, and the claim carries the
 * authorization number. The practice's rule for a visit that comes without one: bill it to
 * the insurance company with payer ID 12115 instead (Stephen Waite, 2026-12-05).
 *
 * Both payers are told by the payer ID of the insurance company (Admin > Practice >
 * Insurance Companies), not by Gifford's mnemonic, so the rule follows whatever mnemonic
 * is mapped to VA Community Care.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Post;

final readonly class VaCommunityCare
{
    /** The payer ID of VA Community Care. */
    public const PAYER_ID = 'VACCN';

    /** The payer ID a VA Community Care visit with no authorization number is billed to. */
    public const UNAUTHORIZED_PAYER_ID = '12115';

    /**
     * Whether a policy of this payer is billed to the other payer.
     *
     * @param string $payerId the payer ID of the insurance company the policy is mapped to
     * @param bool $authorized whether the visit has an authorization number
     */
    public static function billsOtherPayer(string $payerId, bool $authorized): bool
    {
        return !$authorized && strtoupper(trim($payerId)) === self::PAYER_ID;
    }

    /**
     * The problem a visit is held with when no insurance company has the other payer's ID.
     */
    public static function problem(string $mnemonic, string $payerName): string
    {
        return sprintf(
            'payer %s (%s) is VA Community Care and the visit has no authorization number: it is billed to payer ID %s,'
            . ' and no active insurance company has that payer ID; add one under Admin > Practice > Insurance Companies',
            $mnemonic,
            $payerName,
            self::UNAUTHORIZED_PAYER_ID
        );
    }
}
