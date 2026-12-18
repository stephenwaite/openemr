<?php

/**
 * The guarantor of a charge file account.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2024-2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\RrmcCharges\ChargeFile;

final readonly class ChargeFileGuarantor
{
    public function __construct(
        public PersonName $name,
        public Address $address,
        public string $ssn,
    ) {
    }
}
