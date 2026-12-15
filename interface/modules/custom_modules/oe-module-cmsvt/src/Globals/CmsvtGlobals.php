<?php

/**
 * Per-site settings for the CMS Vermont customizations, shown under Administration > Globals.
 *
 * Globals live in each site's database, so every value here is per site. They replace the
 * hardcoded $_SESSION['site_id'] checks of the 7.0.1 customizations.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\Customizations\Globals;

use OpenEMR\Events\Globals\GlobalsInitializedEvent;
use OpenEMR\Services\Globals\GlobalSetting;

final class CmsvtGlobals
{
    public const SECTION = 'CMS Vermont';

    public const ELIG_PROVIDER_ID = 'cmsvt_elig_provider_id';
    public const ELIG_RECEIVER_NAME = 'cmsvt_elig_receiver_name';
    public const BILLING_MANAGER_DOS_MONTHS = 'cmsvt_billing_manager_dos_months';
    public const COLLECTIONS_HIDE_AGENCY_EXPORT = 'cmsvt_collections_hide_agency_export';
    public const ENCOUNTER_REPORT_HIDE_VISIT_DETAILS = 'cmsvt_encounter_report_hide_visit_details';
    public const ENCOUNTER_DATE_LAST_SEEN = 'cmsvt_encounter_date_last_seen';
    public const HL7_MATCH_PATIENT_BY_MRN = 'cmsvt_hl7_match_patient_by_mrn';
    public const LAB_RESULTS_PER_LAB = 'cmsvt_lab_results_per_lab';
    public const LAB_LIST_DEFAULT_REVIEWED = 'cmsvt_lab_list_default_reviewed';
    public const CLAIM_ROUTINE_FOOT_CARE_NPIS = 'cmsvt_claim_routine_foot_care_npis';
    public const CLAIM_NDC_SKIP_PAYER_IDS = 'cmsvt_claim_ndc_skip_payer_ids';
    public const CLAIM_CLOSED_FACILITY_NPIS = 'cmsvt_claim_closed_facility_npis';
    public const CLAIM_RENDERING_PROVIDER_ID = 'cmsvt_claim_rendering_provider_id';
    // Off switches rather than on switches: a module setting nobody has saved reads
    // as false, and CMS must keep the claim rules and menu without saving anything.
    public const CLAIM_RULES_DISABLED = 'cmsvt_claim_rules_disabled';
    public const CLAIM_VTMEDICAID_PORTAL = 'cmsvt_claim_vtmedicaid_portal';
    public const ERA_SECONDARY_WRITEOFF_PAYER_IDS = 'cmsvt_era_secondary_writeoff_payer_ids';
    public const ERA_CONTRACTUAL_CO_BY_PROCEDURE = 'cmsvt_era_contractual_co_by_procedure';
    public const ADJUSTMENT_MEMO_USES_TITLE = 'cmsvt_adjustment_memo_uses_title';
    public const MENU_CHANGES_DISABLED = 'cmsvt_menu_changes_disabled';
    // An on switch: only sites 200 and 4800 use the MIPS quality measure report.
    public const MIPS_REPORTS = 'cmsvt_mips_reports';
    public const MIPS_MEASURES = 'cmsvt_mips_measures';
    // Press Ganey keys keep their 7.0.1 names so existing site values carry over.
    public const PG_CLIENT_ID = 'pg_client_id';
    public const PG_SURVEY_DESIGNATOR = 'pg_survey_designator';

    public function register(GlobalsInitializedEvent $event): void
    {
        $service = $event->getGlobalsService();
        $section = xl(self::SECTION);
        $service->createSection($section);

        $service->appendToSection($section, self::ELIG_PROVIDER_ID, new GlobalSetting(
            xl('Eligibility (270) Provider Override'),
            GlobalSetting::DATA_TYPE_NUMBER,
            '0',
            xl('User ID of the provider whose NPI is sent on every real-time eligibility request. 0 uses each patient\'s own provider.')
        ));
        $service->appendToSection($section, self::ELIG_RECEIVER_NAME, new GlobalSetting(
            xl('Eligibility (270) Receiver Name Override'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('Organization name sent in the eligibility request instead of the facility name. Blank keeps the facility name.')
        ));
        $service->appendToSection($section, self::BILLING_MANAGER_DOS_MONTHS, new GlobalSetting(
            xl('Billing Manager Default Date-of-Service Months'),
            GlobalSetting::DATA_TYPE_NUMBER,
            '0',
            xl('Default Billing Manager search: 0 lists all unbilled encounters, N limits it to the last N months, -1 keeps the stock default (today only).')
        ));
        $service->appendToSection($section, self::COLLECTIONS_HIDE_AGENCY_EXPORT, new GlobalSetting(
            xl('Hide Export to Collections'),
            GlobalSetting::DATA_TYPE_BOOL,
            '0',
            xl('Hide the "Export Selected to Collections" button on the collections report, for sites that do not use a collection agency.')
        ));
        $service->appendToSection($section, self::ENCOUNTER_REPORT_HIDE_VISIT_DETAILS, new GlobalSetting(
            xl('Hide Visit Details in Encounter Reports'),
            GlobalSetting::DATA_TYPE_BOOL,
            '0',
            xl('Show only the facility for each encounter in patient reports, without category, reason, provider, referring provider or POS code.')
        ));
        $service->appendToSection($section, self::ENCOUNTER_DATE_LAST_SEEN, new GlobalSetting(
            xl('Label Onset Date as Date Last Seen'),
            GlobalSetting::DATA_TYPE_BOOL,
            '0',
            xl('On the encounter form, label the onset/hospitalization date "Date Last Seen" (e.g. podiatry routine foot care).')
        ));
        $service->appendToSection($section, self::HL7_MATCH_PATIENT_BY_MRN, new GlobalSetting(
            xl('Match Lab Results by MRN Only'),
            GlobalSetting::DATA_TYPE_BOOL,
            '0',
            xl('Match incoming lab results to patients on the MRN the lab sends (PID-3 = External ID) alone, instead of name, DOB and SSN.')
        ));
        $service->appendToSection($section, self::LAB_RESULTS_PER_LAB, new GlobalSetting(
            xl('Default Lab Results Processed Per Lab'),
            GlobalSetting::DATA_TYPE_NUMBER,
            '0',
            xl('Default for "Results Per Lab" on Electronic Reports (1-50). 0 keeps the stock default of 10.')
        ));
        $service->appendToSection($section, self::LAB_LIST_DEFAULT_REVIEWED, new GlobalSetting(
            xl('Electronic Reports Default to Reviewed'),
            GlobalSetting::DATA_TYPE_BOOL,
            '0',
            xl('Open Electronic Reports filtered to reviewed results instead of received, unreviewed ones.')
        ));
        $service->appendToSection($section, self::CLAIM_ROUTINE_FOOT_CARE_NPIS, new GlobalSetting(
            xl('Claims: Routine Foot Care Billing NPIs'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('Billing facility NPIs (comma-separated) whose claims follow the podiatry rules: date last seen (DTP*304), referring/supervising provider, x-ray referrer and Q7-Q9 modifier checks.')
        ));
        $service->appendToSection($section, self::CLAIM_NDC_SKIP_PAYER_IDS, new GlobalSetting(
            xl('Claims: Payers Without NDCs'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('Payer IDs (comma-separated) that must not receive NDC drug identification (loop 2410) on claims.')
        ));
        $service->appendToSection($section, self::CLAIM_CLOSED_FACILITY_NPIS, new GlobalSetting(
            xl('Claims: Closed Service Facility NPIs'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('Service facility NPIs (comma-separated) that are closed; claims using one get a warning in the claim log.')
        ));
        $service->appendToSection($section, self::CLAIM_RENDERING_PROVIDER_ID, new GlobalSetting(
            xl('Claims: Bill Under Provider'),
            GlobalSetting::DATA_TYPE_NUMBER,
            '0',
            xl('User ID of the provider every claim is billed under ("incident to" billing). 0 bills under each encounter\'s provider.')
        ));
        $service->appendToSection($section, self::CLAIM_RULES_DISABLED, new GlobalSetting(
            xl('Claims: Disable Vermont 837 Rules'),
            GlobalSetting::DATA_TYPE_BOOL,
            '0',
            xl('Send claims with the stock 837P rules instead of the CMS Vermont ones (Vermont Medicaid carrier codes, CLIA, routine foot care, NDC and facility rules). For practices outside CMS that use this module.')
        ));
        $service->appendToSection($section, self::CLAIM_VTMEDICAID_PORTAL, new GlobalSetting(
            xl('Claims: Send Vermont Medicaid Through Its Portal'),
            GlobalSetting::DATA_TYPE_BOOL,
            '0',
            xl('Upload claim files for the X12 partner whose SFTP host is vtmedicaid.com through the Vermont Medicaid web portal (Upload Files), signing in with that partner\'s SFTP login and password, instead of over SFTP. The claim file tracker shows the portal\'s tracking number.')
        ));
        $service->appendToSection($section, self::ERA_SECONDARY_WRITEOFF_PAYER_IDS, new GlobalSetting(
            xl('ERA: Secondary Payers Posted as Write-offs'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('Payer IDs (comma separated) of Medicaid payers of last resort. When one of them pays as a secondary, its CO and PI adjustments are posted as write-offs instead of notes. OA and patient responsibility stay notes.')
        ));
        $service->appendToSection($section, self::ERA_CONTRACTUAL_CO_BY_PROCEDURE, new GlobalSetting(
            xl('ERA: Contractual CO Reasons by Procedure'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('reason:procedure pairs (comma separated), e.g. 97:92015. A CO adjustment with that reason on that procedure is a contractual write-off, so a zero-paid line posts instead of being flagged.')
        ));
        $service->appendToSection($section, self::ADJUSTMENT_MEMO_USES_TITLE, new GlobalSetting(
            xl('Payments: Adjustment Memo Shows Reason Title'),
            GlobalSetting::DATA_TYPE_BOOL,
            '0',
            xl('When posting by hand on an invoice, store the adjustment reason\'s title in the memo instead of its ID, for sites whose Adjustment Reasons list uses codes as IDs. Earlier postings keep what they stored.')
        ));
        $service->appendToSection($section, self::MENU_CHANGES_DISABLED, new GlobalSetting(
            xl('Disable CMS Menu Changes'),
            GlobalSetting::DATA_TYPE_BOOL,
            '0',
            xl('Keep the stock menu: no CMS retargeted menu items and no Press Ganey export or MIPS report entries.')
        ));
        $service->appendToSection($section, self::MIPS_REPORTS, new GlobalSetting(
            xl('Show MIPS Quality Measures Report'),
            GlobalSetting::DATA_TYPE_BOOL,
            '0',
            xl('Add Reports > Clinic > MIPS Quality Measures (eligible patients, their visits and how each measure is met).')
        ));
        $service->appendToSection($section, self::MIPS_MEASURES, new GlobalSetting(
            xl('MIPS Measures Shown'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('Measure numbers the MIPS report offers (comma separated), e.g. 176,410,509 or 039,178,180. Blank shows all: 039, 176, 178, 180, 410, 485 and 509.')
        ));
        $service->appendToSection($section, self::PG_CLIENT_ID, new GlobalSetting(
            xl('Press Ganey Client ID'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('Client ID written to every row of the Press Ganey survey export.')
        ));
        $service->appendToSection($section, self::PG_SURVEY_DESIGNATOR, new GlobalSetting(
            xl('Press Ganey Survey Designator'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('Survey designator written to every row of the Press Ganey survey export.')
        ));
    }
}
