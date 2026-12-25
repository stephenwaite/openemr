<?php

/**
 * What kind of correction a row of Gifford's file is, if any.
 *
 * Gifford's extract says so in action_type (Dan, 2026-12-21): CHARGE, REVERSAL or ADDENDUM.
 * A reversal names the charge it undoes in original_oid, the internal_oid (chg_unique_id) of
 * that charge, and comes with units -1. An addendum is an updated report for a charge sent
 * before: units 0, report_status Addendum, and no original_oid. A row with no action_type,
 * units 0 and report_status Addendum is taken for an addendum too. A CHARGE row with negative
 * units is not a reversal: it stays held for a person, as it always was.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Post;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Reader\RawRow;

enum CorrectionRow: string
{
    case Reversal = 'reversal';
    case Addendum = 'addendum';

    /**
     * @param array<string, string>|RawRow $row the row, by lower-case column name
     */
    public static function of(array|RawRow $row): ?self
    {
        $get = static fn (string $column): string => trim($row instanceof RawRow ? $row->get($column) : ($row[$column] ?? ''));
        $action = strtolower($get('action_type'));
        if ($action === 'reversal') {
            return self::Reversal;
        }
        if ($action === 'addendum') {
            return self::Addendum;
        }
        if ($action === '' && $get('chg_units') === '0' && strtolower($get('report_status')) === 'addendum') {
            return self::Addendum;
        }

        return null;
    }

    /**
     * How a billed claim is corrected, for the payer it went to.
     *
     * @param bool $medicare the claim went to Medicare Part B, which takes no replacement claim
     * @param string $claimNumber the payer's claim number from its 835, '' when none is on file
     */
    public static function claimRoute(bool $medicare, string $claimNumber): string
    {
        if ($medicare) {
            return 'Medicare takes no replacement claim: ask for a clerical reopening on NGSConnex (or send a refund)';
        }
        if ($claimNumber === '') {
            return 'send a replacement claim (Misc Billing Options: Replacement, or Void when nothing else on the claim stands) once the payer\'s 835 gives its claim number (none on file yet)';
        }

        return 'send a replacement claim (Misc Billing Options: Replacement, or Void when nothing else on the claim stands) with payer claim number ' . $claimNumber;
    }
}
