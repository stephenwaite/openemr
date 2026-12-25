<?php

/**
 * Step 3's decision for one policy: the action and, where it adds or replaces
 * one, the dates.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\RrmcCharges\Patient;

final readonly class PolicyDecision
{
    /**
     * @param ?\DateTimeImmutable $start the new policy's first day (Add, Replace)
     * @param ?\DateTimeImmutable $priorEnd the last day of the policy on file (Replace)
     * @param string $reason why a Refuse could not be done
     */
    public function __construct(
        public PolicyAction $action,
        public ?\DateTimeImmutable $start = null,
        public ?\DateTimeImmutable $priorEnd = null,
        public string $reason = '',
    ) {
    }
}
