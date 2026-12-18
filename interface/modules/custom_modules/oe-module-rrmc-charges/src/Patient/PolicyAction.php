<?php

/**
 * What step 3 does with one of a patient's policies (PolicyChange).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\RrmcCharges\Patient;

enum PolicyAction
{
    /** The patient has no policy of this type: add the file's. */
    case Add;
    /** The file's policy is the one on file. */
    case Leave;
    /** RRMC sent what it sent before; the policy on file was changed in OpenEMR and stays. */
    case LeaveEdited;
    /** The policy on file differs and the account file cannot say whether RRMC changed it. */
    case LeaveUnsure;
    /** RRMC sent something new: end the policy on file and add the file's. */
    case Replace;
    /** RRMC sent something new, but the dates do not allow a second policy. */
    case Refuse;
}
