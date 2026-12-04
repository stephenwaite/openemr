<?php

/**
 * Who referred a posted charge, as Gifford's file has it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Billing;

use OpenEMR\Billing\X12\LineProvider;

interface LineReferrers
{
    /**
     * The referring provider of the charge posted as billing line $billingId, or null
     * when the line is not from a Gifford file or its row has no 10-digit NPI.
     */
    public function ofBillingLine(int $billingId): ?LineProvider;
}
