<?php

/**
 * Picks the payer a visit's next claim goes to, as the Billing Manager preselects it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\Customizations\Billing\Nightly;

final readonly class PayerOrder
{
    private const TYPES = ['primary', 'secondary', 'tertiary'];

    /**
     * The policies in effect on the day, primary first. As in getEffectiveInsurances(), the
     * latest start wins and a missing rank ends the list: a secondary without a primary is
     * not billed. Policies that start the same day go to the higher id.
     *
     * @param list<Policy> $policies the patient's
     * @return list<Policy>
     */
    public static function inEffect(array $policies, string $day): array
    {
        $order = [];
        foreach (self::TYPES as $type) {
            $candidates = array_filter(
                $policies,
                static fn (Policy $p): bool => $p->type === $type && $p->covers($day)
            );
            usort($candidates, static fn (Policy $a, Policy $b): int => [$b->start, $b->id] <=> [$a->start, $a->id]);
            $policy = $candidates[0] ?? null;
            if ($policy === null || $policy->companyId === 0) {
                break;
            }
            $order[] = $policy;
        }

        return $order;
    }

    /**
     * The payer after the ones that have finished with the visit, or null when none is left.
     *
     * @param list<Policy> $inEffect from inEffect()
     * @param int $levelClosed form_encounter.last_level_closed: how many payers have finished
     */
    public static function next(array $inEffect, int $levelClosed): ?Policy
    {
        return $inEffect[$levelClosed] ?? null;
    }
}
