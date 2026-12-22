<?php

/**
 * Wires the Sunflower settings and listeners to core events.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\Sunflower;

use Cmsvt\OpenEMR\Modules\Sunflower\Billing\AdjustmentMemoReason;
use Cmsvt\OpenEMR\Modules\Sunflower\Billing\EraAdjustmentPolicy;
use Cmsvt\OpenEMR\Modules\Sunflower\Billing\PayerRouting;
use Cmsvt\OpenEMR\Modules\Sunflower\Eligibility\EligibilityProviderOverride;
use Cmsvt\OpenEMR\Modules\Sunflower\Globals\SunflowerGlobals;
use Cmsvt\OpenEMR\Modules\Sunflower\Statements\StatementLetterhead;
use Cmsvt\OpenEMR\Modules\Sunflower\Statements\StatementLog;
use DateTimeImmutable;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Billing\BillingManagerPayerWarningsEvent;
use OpenEMR\Events\Billing\EligibilityRequestFilterEvent;
use OpenEMR\Events\Billing\EraAdjustmentPolicyEvent;
use OpenEMR\Events\Billing\InvoiceAdjustmentReasonEvent;
use OpenEMR\Events\Billing\PatientStatementSentEvent;
use OpenEMR\Events\Billing\TextStatementPdfEvent;
use OpenEMR\Events\Globals\GlobalsInitializedEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final readonly class Bootstrap
{
    public function __construct(
        private EventDispatcherInterface $eventDispatcher,
        private OEGlobalsBag $globals,
    ) {
    }

    public function subscribeToEvents(): void
    {
        $this->eventDispatcher->addListener(
            GlobalsInitializedEvent::EVENT_HANDLE,
            (new SunflowerGlobals())->register(...)
        );
        $this->eventDispatcher->addListener(
            EligibilityRequestFilterEvent::EVENT_NAME,
            (new EligibilityProviderOverride($this->globals))->apply(...)
        );
        $this->eventDispatcher->addListener(
            EraAdjustmentPolicyEvent::EVENT_NAME,
            (new EraAdjustmentPolicy($this->globals))->apply(...)
        );
        $this->eventDispatcher->addListener(
            InvoiceAdjustmentReasonEvent::EVENT_NAME,
            (new AdjustmentMemoReason($this->globals))->apply(...)
        );
        $this->eventDispatcher->addListener(
            PatientStatementSentEvent::EVENT_NAME,
            (new StatementLog())->record(...)
        );
        $this->eventDispatcher->addListener(
            TextStatementPdfEvent::EVENT_NAME,
            (new StatementLetterhead($this->globals))->apply(...)
        );
        $this->eventDispatcher->addListener(
            BillingManagerPayerWarningsEvent::EVENT_NAME,
            (new PayerRouting($this->globals, new DateTimeImmutable('today')))->apply(...)
        );
    }
}
