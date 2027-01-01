<?php

/**
 * Sorts the unbilled claims into the ones ready to send and the ones held, with why.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\Customizations\Billing\Nightly;

use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final readonly class NightlyClaims
{
    /**
     * @param list<UnbilledClaim> $ready
     * @param list<array{claim: UnbilledClaim, reasons: non-empty-list<string>}> $held
     */
    private function __construct(public array $ready, public array $held)
    {
    }

    /**
     * @param list<UnbilledClaim> $claims
     */
    public static function sort(array $claims, EventDispatcherInterface $dispatcher): self
    {
        $event = new ClaimHoldsEvent($claims);
        $dispatcher->dispatch($event, ClaimHoldsEvent::EVENT_NAME);
        $ready = [];
        $held = [];
        foreach ($claims as $claim) {
            $reasons = [...self::reasons($claim), ...$event->reasonsFor($claim)];
            if ($reasons === []) {
                $ready[] = $claim;
            } else {
                $held[] = ['claim' => $claim, 'reasons' => $reasons];
            }
        }

        return new self($ready, $held);
    }

    /**
     * The ready claims by the X12 partner whose file they go in, by partner name.
     *
     * @return array<string, array{claims: int, resubmitted: int, charges: float}>
     */
    public function byPartner(): array
    {
        $files = [];
        foreach ($this->ready as $claim) {
            $name = $claim->payer->partnerName ?? '';
            $files[$name] ??= ['claims' => 0, 'resubmitted' => 0, 'charges' => 0.0];
            $files[$name]['claims']++;
            $files[$name]['resubmitted'] += $claim->sentBefore ? 1 : 0;
            $files[$name]['charges'] += $claim->charges;
        }
        ksort($files);

        return $files;
    }

    /**
     * How many claims each reason holds, most first. A claim can have several.
     *
     * @return array<string, int>
     */
    public function byReason(): array
    {
        $counts = [];
        foreach ($this->held as $row) {
            foreach ($row['reasons'] as $reason) {
                $counts[$reason] = ($counts[$reason] ?? 0) + 1;
            }
        }
        arsort($counts);

        return $counts;
    }

    /**
     * @return list<string>
     */
    private static function reasons(UnbilledClaim $claim): array
    {
        $reasons = [];
        if ($claim->codes === []) {
            $reasons[] = 'no procedure line';
        }
        if (!$claim->authorized) {
            $reasons[] = 'a line is not authorized';
        }
        if (!$claim->justified) {
            $reasons[] = 'a line has no diagnosis';
        }
        if ($claim->partBilled) {
            $reasons[] = 'part of the visit is already billed';
        }
        if (!$claim->insured) {
            $reasons[] = 'no insurance on the date of service';
        } elseif ($claim->payer === null) {
            $reasons[] = 'no payer left to bill';
        } else {
            if ($claim->levelClosed > 0) {
                $reasons[] = 'secondary: check that it did not cross over';
            }
            if ($claim->payer->partnerId === 0) {
                $reasons[] = 'payer has no X12 partner';
            }
        }

        return $reasons;
    }
}
