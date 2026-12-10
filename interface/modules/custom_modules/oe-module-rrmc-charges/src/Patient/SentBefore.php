<?php

/**
 * Did RRMC's last file have the same policy in this slot? The account file
 * keeps what step 3 last built from RRMC's file, so the row from before this
 * file is compared with the account built from it.
 *
 * The account file's columns are narrower than what step 3 holds (a group
 * number over 10 characters), so both sides are cut to the columns' widths
 * first. A company id over 999 used to be cut to three characters as well; a
 * stored three-character code that is the start of a longer id is that id.
 * 7.0.2 saved the primary's policy number as the
 * secondary's. A secondary is compared as the primary is all the same: when
 * RRMC's secondary differs from the stored number it counts as a change, so
 * step 3 ends the policy on file and adds RRMC's (Stephen, 2026-12-08), not
 * left for the biller to check. A secondary that was edited in
 * OpenEMR is replaced once that way; from then on the stored number is RRMC's
 * and the edit stays.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\RrmcCharges\Patient;

use Cmsvt\OpenEMR\Modules\RrmcCharges\Account\AccountRecord;
use Cmsvt\OpenEMR\Modules\RrmcCharges\Account\LegacyCode;

final class SentBefore
{
    private const OLD_COMPANY_WIDTH = 3;
    private const POLICY_WIDTH = 20;
    private const PRIMARY_GROUP_WIDTH = 10;
    private const SECONDARY_GROUP_WIDTH = 15;

    /**
     * @param ?AccountRecord $previous the account file's row before this file; null for a new account
     * @return ?bool null when the account file cannot tell
     */
    public static function same(?AccountRecord $previous, AccountRecord $account, bool $primary): ?bool
    {
        if ($previous === null) {
            return null;
        }
        if ($primary) {
            return self::company($previous->prins, $account->prins)
                && self::text($previous->prgroup, $account->prgroup, self::PRIMARY_GROUP_WIDTH)
                && self::text($previous->pripol->toString(), $account->pripol->toString(), self::POLICY_WIDTH);
        }
        return self::company($previous->seins, $account->seins)
            && self::text($previous->segroup, $account->segroup, self::SECONDARY_GROUP_WIDTH)
            && self::text($previous->secpol->toString(), $account->secpol->toString(), self::POLICY_WIDTH);
    }

    private static function company(string $before, string $now): bool
    {
        $before = trim($before);
        $now = trim($now);
        return LegacyCode::same($before, $now)
            || (strlen($before) === self::OLD_COMPANY_WIDTH && strlen($now) > self::OLD_COMPANY_WIDTH && str_starts_with($now, $before));
    }

    private static function text(string $before, string $now, int $width): bool
    {
        return trim(substr($before, 0, $width)) === trim(substr($now, 0, $width));
    }
}
