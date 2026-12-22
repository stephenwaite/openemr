<?php

/**
 * Lets listeners warn the biller, on a Billing Manager encounter row, that a
 * payer offered in the row's "Bill" list is the wrong one for the claim (for
 * example a plan that no longer takes that kind of claim). Warnings are per
 * insurance company; the page lists each one under the row with its payer's name.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Billing;

use Symfony\Contracts\EventDispatcher\Event;

final class BillingManagerPayerWarningsEvent extends Event
{
    public const EVENT_NAME = 'billing.billing_manager.payer_warnings';

    /** @var array<int, list<string>> insurance company id => warnings */
    private array $warnings = [];

    /**
     * @param list<int> $insuranceCompanyIds the companies offered in the row's "Bill" list
     */
    public function __construct(
        public readonly int $pid,
        public readonly int $encounter,
        public readonly array $insuranceCompanyIds,
    ) {
    }

    public function addWarning(int $insuranceCompanyId, string $message): void
    {
        $this->warnings[$insuranceCompanyId][] = $message;
    }

    /**
     * @return list<string>
     */
    public function warningsFor(int $insuranceCompanyId): array
    {
        return $this->warnings[$insuranceCompanyId] ?? [];
    }
}
