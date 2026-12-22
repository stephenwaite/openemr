<?php

/**
 * The Sunflower section of Administration > Globals.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\Sunflower\Globals;

use OpenEMR\Events\Globals\GlobalsInitializedEvent;
use OpenEMR\Services\Globals\GlobalSetting;

final class SunflowerGlobals
{
    public const SECTION = 'Sunflower';

    public const ELIG_PROVIDER_ID = 'sunflower_elig_provider_id';
    public const ELIG_RECEIVER_NAME = 'sunflower_elig_receiver_name';
    public const ERA_SECONDARY_WRITEOFF_PAYER_IDS = 'sunflower_era_secondary_writeoff_payer_ids';
    public const ERA_CONTRACTUAL_CO_BY_PROCEDURE = 'sunflower_era_contractual_co_by_procedure';
    public const ADJUSTMENT_MEMO_USES_TITLE = 'sunflower_adjustment_memo_uses_title';
    public const STATEMENT_LETTERHEAD = 'sunflower_statement_letterhead';
    public const ROUTING_START_DATE = 'sunflower_routing_start_date';
    public const ROUTING_MEDICAL_INSURANCE_IDS = 'sunflower_routing_medical_insurance_ids';
    public const ROUTING_VISION_INSURANCE_IDS = 'sunflower_routing_vision_insurance_ids';
    public const ROUTING_OPHTHALMOLOGIST_IDS = 'sunflower_routing_ophthalmologist_ids';
    public const ROUTING_OPTOMETRIST_IDS = 'sunflower_routing_optometrist_ids';
    public const ROUTING_ROUTINE_PROCEDURE_CODES = 'sunflower_routing_routine_procedure_codes';
    public const ROUTING_ROUTINE_DIAGNOSIS_CODES = 'sunflower_routing_routine_diagnosis_codes';
    public const ROUTING_MEDICAL_LEAVE_OFF_CODES = 'sunflower_routing_medical_leave_off_codes';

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
        $service->appendToSection($section, self::STATEMENT_LETTERHEAD, new GlobalSetting(
            xl('Statements: Print on Letterhead'),
            GlobalSetting::DATA_TYPE_BOOL,
            '0',
            xl('Make text statements (Statement Appearance: Plain Text) with the site\'s create_cms_statement() layout and print them over the PNG named in Statement Logo.')
        ));
        $service->appendToSection($section, self::ROUTING_START_DATE, new GlobalSetting(
            xl('Payer Routing: Start Date'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('Claims sent on or after this date (YYYY-MM-DD) are checked against the routing below, whatever the date of service. Blank turns the checks off.')
        ));
        $service->appendToSection($section, self::ROUTING_MEDICAL_INSURANCE_IDS, new GlobalSetting(
            xl('Payer Routing: Medical Plan Insurance Companies'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('Insurance company IDs (comma separated) of the plan that takes medical eye care by the ophthalmologists (Sunflower Health Plan).')
        ));
        $service->appendToSection($section, self::ROUTING_VISION_INSURANCE_IDS, new GlobalSetting(
            xl('Payer Routing: Vision Plan Insurance Companies'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('Insurance company IDs (comma separated) of the plan that takes routine vision and all optometry (Centene Vision).')
        ));
        $service->appendToSection($section, self::ROUTING_OPHTHALMOLOGIST_IDS, new GlobalSetting(
            xl('Payer Routing: Ophthalmologists'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('User IDs (comma separated) of the ophthalmologists: medical eye care to the medical plan, routine vision to the vision plan.')
        ));
        $service->appendToSection($section, self::ROUTING_OPTOMETRIST_IDS, new GlobalSetting(
            xl('Payer Routing: Optometrists'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('User IDs (comma separated) of the optometrists: every claim to the vision plan.')
        ));
        $service->appendToSection($section, self::ROUTING_ROUTINE_PROCEDURE_CODES, new GlobalSetting(
            xl('Payer Routing: Routine Procedure Codes'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('CPT/HCPCS codes (comma separated; a trailing * matches a prefix) of a routine vision visit.')
        ));
        $service->appendToSection($section, self::ROUTING_ROUTINE_DIAGNOSIS_CODES, new GlobalSetting(
            xl('Payer Routing: Routine Diagnosis Codes'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('ICD-10 codes (comma separated; a trailing * matches a prefix) of a routine vision visit. A visit is routine when all its procedures and all its diagnoses are on these lists.')
        ));
        $service->appendToSection($section, self::ROUTING_MEDICAL_LEAVE_OFF_CODES, new GlobalSetting(
            xl('Payer Routing: Codes to Leave Off Medical Claims'),
            GlobalSetting::DATA_TYPE_TEXT,
            '',
            xl('Codes (comma separated) to warn about on a medical eye care claim to the medical plan, such as 92015.')
        ));
    }
}
