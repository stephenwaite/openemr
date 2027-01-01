<?php

/**
 * The claim number OpenEMR sends as CLM01 and gets back in CLP01 and TRN02: <pid>-<encounter>
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026-2027 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\ClaimFiles;

final readonly class ClaimId
{
    public function __construct(
        public int $pid,
        public int $encounter,
    ) {
    }

    /**
     * Some payers return the number with a space for the hyphen, or with neither.
     * Without one, another patient's number can read the same (1-234 and 12-34), so a match is
     * shown with the number as the payer sent it.
     */
    public function matches(string $value): bool
    {
        return in_array(
            trim($value),
            [$this->pid . '-' . $this->encounter, $this->pid . ' ' . $this->encounter, $this->pid . $this->encounter],
            true
        );
    }
}
