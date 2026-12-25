<?php

/**
 * One row of the payer code page: RRMC's payer code and the insurance company
 * step 3 gives a patient who arrives with it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\RrmcCharges\Payer;

final readonly class PayerCode
{
    /**
     * @param string $companyKey what the mapping holds (an insurance company id; blank or text in old rows)
     * @param ?string $companyName null when no insurance company has that id
     */
    public function __construct(
        public string $rrmcCode,
        public string $companyKey,
        public ?string $companyName,
        public bool $companyInactive,
        public string $note,
    ) {
    }
}
