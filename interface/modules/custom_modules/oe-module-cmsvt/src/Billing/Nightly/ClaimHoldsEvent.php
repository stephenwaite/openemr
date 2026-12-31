<?php

/**
 * Lets a module hold claims back from the nightly run for its own reasons.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\Customizations\Billing\Nightly;

final class ClaimHoldsEvent
{
    /**
     * Listeners in other modules use this text, not the constant: this class is only
     * there when the CMS module is on.
     */
    public const EVENT_NAME = 'cmsvt.nightly_claims.holds';

    /** @var array<string, list<string>> UnbilledClaim::key() => reasons */
    private array $reasons = [];

    /**
     * @param list<UnbilledClaim> $claims every unbilled claim of the site
     */
    public function __construct(public readonly array $claims)
    {
    }

    /**
     * @param string $reason a few words; claims are counted by it, so no patient details
     */
    public function hold(UnbilledClaim $claim, string $reason): void
    {
        $this->reasons[$claim->key()][] = $reason;
    }

    /**
     * @return list<string>
     */
    public function reasonsFor(UnbilledClaim $claim): array
    {
        return $this->reasons[$claim->key()] ?? [];
    }
}
