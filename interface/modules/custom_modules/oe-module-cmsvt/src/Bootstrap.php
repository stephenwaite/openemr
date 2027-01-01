<?php

/**
 * Wires the CMS Vermont customizations into OpenEMR's event system.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\Customizations;

use Cmsvt\OpenEMR\Modules\Customizations\Billing\AdjustmentMemoReason;
use Cmsvt\OpenEMR\Modules\Customizations\Billing\BillingManagerDefaults;
use Cmsvt\OpenEMR\Modules\Customizations\Billing\ClaimOptions;
use Cmsvt\OpenEMR\Modules\Customizations\Billing\CollectionsReportOptions;
use Cmsvt\OpenEMR\Modules\Customizations\Billing\EraAdjustmentPolicy;
use Cmsvt\OpenEMR\Modules\Customizations\Command\CheckVtMedicaidPortalCommand;
use Cmsvt\OpenEMR\Modules\Customizations\Command\ImportProcFileCommand;
use Cmsvt\OpenEMR\Modules\Customizations\Command\IncreaseFeesCommand;
use Cmsvt\OpenEMR\Modules\Customizations\Command\NightlyClaimsCommand;
use Cmsvt\OpenEMR\Modules\Customizations\Command\UpdateX12SftpPasswordCommand;
use Cmsvt\OpenEMR\Modules\Customizations\Eligibility\EligibilityProviderOverride;
use Cmsvt\OpenEMR\Modules\Customizations\Encounter\EncounterFormLabels;
use Cmsvt\OpenEMR\Modules\Customizations\Encounter\EncounterReportOptions;
use Cmsvt\OpenEMR\Modules\Customizations\Globals\CmsvtGlobals;
use Cmsvt\OpenEMR\Modules\Customizations\Labs\LabOptions;
use Cmsvt\OpenEMR\Modules\Customizations\Menu\CmsvtMenu;
use Cmsvt\OpenEMR\Modules\Customizations\Statements\PatientStatementLog;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Billing\BillingManagerDefaultsFilterEvent;
use OpenEMR\Events\Billing\Claim837PRulesEvent;
use OpenEMR\Events\Billing\ClaimProviderFilterEvent;
use OpenEMR\Events\Billing\CollectionsReportFilterEvent;
use OpenEMR\Events\Billing\EligibilityRequestFilterEvent;
use OpenEMR\Events\Billing\EraAdjustmentPolicyEvent;
use OpenEMR\Events\Billing\InvoiceAdjustmentReasonEvent;
use OpenEMR\Events\Billing\PatientStatementSavedEvent;
use OpenEMR\Events\Billing\StatementPrintSuggestionFilterEvent;
use OpenEMR\Events\Billing\X12RemoteFilenameFilterEvent;
use OpenEMR\Events\Billing\X12RemoteTransportEvent;
use OpenEMR\Events\Command\CommandRunnerFilterEvent;
use OpenEMR\Events\Core\TemplatePageEvent;
use OpenEMR\Events\Encounter\EncounterReportFilterEvent;
use OpenEMR\Events\Globals\GlobalsInitializedEvent;
use OpenEMR\Events\Orders\Hl7ResultsImportFilterEvent;
use OpenEMR\Events\Orders\LabResultsListFilterEvent;
use OpenEMR\Menu\MenuEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final readonly class Bootstrap
{
    public function __construct(private EventDispatcherInterface $eventDispatcher)
    {
    }

    public function subscribeToEvents(): void
    {
        $this->eventDispatcher->addListener(
            CommandRunnerFilterEvent::EVENT_NAME,
            $this->registerCommands(...)
        );
        $this->eventDispatcher->addListener(
            GlobalsInitializedEvent::EVENT_HANDLE,
            (new CmsvtGlobals())->register(...)
        );
        $globals = OEGlobalsBag::getInstance();
        $this->eventDispatcher->addListener(
            EligibilityRequestFilterEvent::EVENT_NAME,
            (new EligibilityProviderOverride($globals))->apply(...)
        );
        $this->eventDispatcher->addListener(
            BillingManagerDefaultsFilterEvent::EVENT_NAME,
            (new BillingManagerDefaults($globals))->apply(...)
        );
        $this->eventDispatcher->addListener(
            CollectionsReportFilterEvent::EVENT_NAME,
            (new CollectionsReportOptions($globals))->apply(...)
        );
        $this->eventDispatcher->addListener(
            EncounterReportFilterEvent::EVENT_NAME,
            (new EncounterReportOptions($globals))->apply(...)
        );
        $this->eventDispatcher->addListener(
            TemplatePageEvent::RENDER_EVENT,
            (new EncounterFormLabels($globals))->apply(...)
        );
        $this->eventDispatcher->addListener(
            MenuEvent::MENU_UPDATE,
            (new CmsvtMenu($globals))->apply(...)
        );
        $this->eventDispatcher->addListener(
            EraAdjustmentPolicyEvent::EVENT_NAME,
            (new EraAdjustmentPolicy($globals))->apply(...)
        );
        $this->eventDispatcher->addListener(
            InvoiceAdjustmentReasonEvent::EVENT_NAME,
            (new AdjustmentMemoReason($globals))->apply(...)
        );
        $claimOptions = new ClaimOptions($globals);
        $this->eventDispatcher->addListener(
            Claim837PRulesEvent::EVENT_NAME,
            $claimOptions->applyRules(...)
        );
        $this->eventDispatcher->addListener(
            ClaimProviderFilterEvent::EVENT_NAME,
            $claimOptions->applyProvider(...)
        );
        $this->eventDispatcher->addListener(
            X12RemoteFilenameFilterEvent::EVENT_NAME,
            $claimOptions->applyRemoteFilename(...)
        );
        $this->eventDispatcher->addListener(
            X12RemoteTransportEvent::EVENT_NAME,
            $claimOptions->applyRemoteTransport(...)
        );
        $labOptions = new LabOptions($globals);
        $this->eventDispatcher->addListener(
            Hl7ResultsImportFilterEvent::EVENT_NAME,
            $labOptions->applyToImport(...)
        );
        $this->eventDispatcher->addListener(
            LabResultsListFilterEvent::EVENT_NAME,
            $labOptions->applyToList(...)
        );
        $statementLog = new PatientStatementLog();
        $this->eventDispatcher->addListener(
            PatientStatementSavedEvent::EVENT_NAME,
            $statementLog->record(...)
        );
        $this->eventDispatcher->addListener(
            StatementPrintSuggestionFilterEvent::EVENT_NAME,
            $statementLog->suggestPrint(...)
        );
    }

    public function registerCommands(CommandRunnerFilterEvent $event): void
    {
        $event->setCommand(UpdateX12SftpPasswordCommand::class, new UpdateX12SftpPasswordCommand());
        $event->setCommand(IncreaseFeesCommand::class, new IncreaseFeesCommand());
        $event->setCommand(ImportProcFileCommand::class, new ImportProcFileCommand());
        $event->setCommand(CheckVtMedicaidPortalCommand::class, new CheckVtMedicaidPortalCommand());
        $event->setCommand(NightlyClaimsCommand::class, new NightlyClaimsCommand($this->eventDispatcher));
    }
}
