<?php

/**
 * An insurance policy as the nightly claims command reads it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\Customizations\Billing\Nightly;

final readonly class Policy
{
    /**
     * @param string $type primary, secondary or tertiary
     * @param int $companyId insurance_companies.id, 0 when the policy names no company
     * @param string $start Y-m-d, or '' when the policy has no start date
     * @param string $end Y-m-d, or '' when the policy has not ended
     * @param int $partnerId the company's default X12 partner, 0 when it has none
     */
    public function __construct(
        public int $id,
        public string $type,
        public int $companyId,
        public string $start,
        public string $end,
        public string $companyName,
        public int $partnerId,
        public string $partnerName,
    ) {
    }

    public function covers(string $day): bool
    {
        return ($this->start === '' || $this->start <= $day) && ($this->end === '' || $this->end >= $day);
    }
}
