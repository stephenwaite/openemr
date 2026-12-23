<?php

/**
 * Status of a staged charge line (gifford_charge_line.status).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Stage;

enum LineStatus: string
{
    /** No problems: ready to post. */
    case Staged = 'staged';
    /** Has problems: never posted until they are resolved. */
    case Held = 'held';
    /** Billed: patient, encounter and billing line written. */
    case Posted = 'posted';
    /** The same charge was already posted from an earlier file; not posted again. */
    case Duplicate = 'duplicate';
    /** A person chose not to post it. */
    case Skipped = 'skipped';
    /** A charge Gifford reversed: not posted, or taken off the fee sheet. */
    case Reversed = 'reversed';
    /** A reversal row whose charge is reversed: nothing to post. */
    case Reversal = 'reversal';
    /** An addendum row (an updated report for a charge sent before): nothing to post. */
    case Addendum = 'addendum';
}
