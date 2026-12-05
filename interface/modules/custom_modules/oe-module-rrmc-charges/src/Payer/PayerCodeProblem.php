<?php

/**
 * What is wrong with the payer code page's form, if anything.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\RrmcCharges\Payer;

enum PayerCodeProblem
{
    case None;
    /** RRMC's code is not 1 to 5 letters or digits. */
    case Code;
    /** No insurance company id was given. */
    case Company;
}
