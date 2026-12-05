<?php

/**
 * A provider named on one 837P service line (loop 2420) in place of the claim's.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\X12;

final readonly class LineProvider
{
    /**
     * The address is sent for an ordering provider (N3 and N4) when it has a street and
     * a city; a referring provider's is never sent.
     */
    public function __construct(
        public string $lastName,
        public string $firstName,
        public string $npi,
        public string $middleName = '',
        public string $street = '',
        public string $city = '',
        public string $state = '',
        public string $zip = '',
    ) {
    }
}
