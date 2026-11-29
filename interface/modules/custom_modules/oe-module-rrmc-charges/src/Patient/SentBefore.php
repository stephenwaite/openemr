<?php

/**
 * Did RRMC's last file have the same policy in this slot? The account file
 * keeps what step 3 last built from RRMC's file, so the row from before this
 * file is compared with the account built from it.
 *
 * The account file's columns are narrower than what step 3 holds (a company
 * id over 999, a group number over 10 characters), so both sides are cut to
 * the columns' widths first. 7.0.2 saved the primary's policy number as the
 * secondary's; for a secondary whose stored policy number is the primary's,
 * the number says nothing: a changed company or group number is still a
 * change, the rest cannot be told.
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
    private const COMPANY_WIDTH = 3;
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
        if (
            !self::company($previous->seins, $account->seins)
            || !self::text($previous->segroup, $account->segroup, self::SECONDARY_GROUP_WIDTH)
        ) {
            return false;
        }
        $stored = trim($previous->secpol->toString());
        if ($stored !== '' && $stored === trim($previous->pripol->toString())) {
            return null;
        }
        return self::text($stored, $account->secpol->toString(), self::POLICY_WIDTH);
    }

    private static function company(string $before, string $now): bool
    {
        return LegacyCode::same(trim($before), trim(substr(trim($now), 0, self::COMPANY_WIDTH)));
    }

    private static function text(string $before, string $now, int $width): bool
    {
        return trim(substr($before, 0, $width)) === trim(substr($now, 0, $width));
    }
}
