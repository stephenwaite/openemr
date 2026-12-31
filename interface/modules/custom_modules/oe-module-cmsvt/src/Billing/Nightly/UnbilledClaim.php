<?php

/**
 * A visit with charges not billed yet, and the payer its next claim goes to.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\Customizations\Billing\Nightly;

final readonly class UnbilledClaim
{
    /**
     * @param string $day date of service, Y-m-d
     * @param list<string> $codes the visit's procedure codes
     * @param list<string> $diagnoses the visit's diagnosis codes, as stored
     * @param float $charges total of the procedure lines
     * @param int $levelClosed how many payers have finished with the visit
     * @param bool $insured whether any policy was in effect on the date of service
     * @param ?Policy $payer null when there is no payer left to bill
     * @param bool $sentBefore a claim went out for the visit before
     * @param bool $partBilled some of the visit's procedure lines are already billed
     * @param bool $authorized every line of the visit is authorized
     * @param bool $justified every procedure line points to a diagnosis
     */
    public function __construct(
        public int $pid,
        public int $encounter,
        public string $day,
        public array $codes,
        public array $diagnoses,
        public float $charges,
        public int $levelClosed,
        public bool $insured,
        public ?Policy $payer,
        public bool $sentBefore,
        public bool $partBilled,
        public bool $authorized,
        public bool $justified,
    ) {
    }

    /**
     * The id the Billing Manager shows beside the patient's name.
     */
    public function key(): string
    {
        return $this->pid . '-' . $this->encounter;
    }
}
