<?php

/**
 * Finds and writes the site's patients, policies, providers, encounters and billing
 * lines for posted Gifford charges.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Post;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Measure\Measure;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Measure\MeasureRules;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Model\ChargeRecord;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Model\EncounterRecord;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Model\PatientRecord;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Model\PolicyRecord;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Parse\GiffordValues;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;

/**
 * Rows are written directly rather than through the core services, which take the
 * logged-in user from the session; the hourly import runs with no user. Each write
 * matches what the screens save, and every new row gets its uuid as core's would.
 */
final class SiteWriter
{
    /** forms.user for the encounters the import creates. */
    public const IMPORT_USER = 'gifford-import';

    private const POLICY_TYPES = [1 => 'primary', 2 => 'secondary', 3 => 'tertiary'];

    public function findPatientByMrn(string $mrn): ?int
    {
        $pid = QueryUtils::fetchSingleValue('SELECT `pid` FROM `patient_data` WHERE `pubpid` = ? ORDER BY `pid` LIMIT 1', 'pid', [$mrn]);

        return is_numeric($pid) ? (int) $pid : null;
    }

    /**
     * A new patient with the Gifford MRN as the external id (pubpid).
     */
    public function createPatient(PatientRecord $patient): int
    {
        $next = QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(`pid`), 0) + 1 AS `pid` FROM `patient_data`', 'pid');
        $pid = is_numeric($next) ? (int) $next : 1;
        $a = $patient->address;
        QueryUtils::sqlInsert(
            'INSERT INTO `patient_data` (`uuid`, `pid`, `pubpid`, `lname`, `fname`, `DOB`, `sex`, `street`, `street_line_2`,'
            . ' `city`, `state`, `postal_code`, `phone_home`, `email`, `date`, `regdate`)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [
                UuidRegistry::getRegistryForTable('patient_data')->createUuid(),
                $pid,
                $patient->mrn,
                $patient->lastName,
                $patient->firstName,
                $patient->dateOfBirth->format('Y-m-d'),
                $patient->sex,
                $a->street,
                $a->street2,
                $a->city,
                $a->state,
                $a->postalCode,
                $patient->phone,
                $patient->email,
            ]
        );

        return $pid;
    }

    /**
     * The patient's policy of this rank in force on the date: its insurance company and
     * member id; null when there is none.
     *
     * @return ?array{provider: int, member: string}
     */
    public function policyInForce(int $pid, int $rank, \DateTimeImmutable $date): ?array
    {
        $type = self::POLICY_TYPES[$rank] ?? null;
        if ($type === null) {
            return null;
        }
        $day = $date->format('Y-m-d');
        $row = QueryUtils::querySingleRow(
            'SELECT `provider`, `policy_number` FROM `insurance_data` WHERE `pid` = ? AND `type` = ?'
            . ' AND (`date` IS NULL OR `date` <= ?) AND (`date_end` IS NULL OR `date_end` >= ?)'
            . ' ORDER BY `date` DESC LIMIT 1',
            [$pid, $type, $day, $day]
        );
        if (!is_array($row) || !is_numeric($row['provider'] ?? null)) {
            return null;
        }

        return ['provider' => (int) $row['provider'], 'member' => is_string($row['policy_number'] ?? null) ? $row['policy_number'] : ''];
    }

    /**
     * Make the policy the patient's policy of its rank from $dateOfService on. Nothing is
     * written when the policy in effect then is already this payer and member id. Otherwise
     * a policy dated $dateOfService is added (or the one already dated that day is
     * replaced), and an earlier open-ended one of that rank ends the day before.
     */
    public function ensurePolicy(int $pid, PolicyRecord $policy, int $insuranceCompanyId, PatientRecord $patient, \DateTimeImmutable $dateOfService): void
    {
        $type = self::POLICY_TYPES[$policy->rank] ?? null;
        if ($type === null) {
            throw new \LogicException('Policy rank must be 1, 2 or 3');
        }
        $dos = $dateOfService->format('Y-m-d');
        $current = QueryUtils::querySingleRow(
            'SELECT `id`, `provider`, `policy_number`, `date` FROM `insurance_data` WHERE `pid` = ? AND `type` = ?'
            . ' AND (`date` IS NULL OR `date` <= ?) AND (`date_end` IS NULL OR `date_end` >= ?)'
            . ' ORDER BY `date` DESC LIMIT 1',
            [$pid, $type, $dos, $dos]
        );
        if (
            is_array($current)
            && is_numeric($current['provider'] ?? null) && (int) $current['provider'] === $insuranceCompanyId
            && ($current['policy_number'] ?? null) === $policy->memberId
        ) {
            return;
        }

        $self = $policy->relationship === 'self';
        $a = $patient->address;
        $values = [
            'provider' => $insuranceCompanyId,
            'policy_number' => $policy->memberId,
            'group_number' => $policy->groupNumber,
            'plan_name' => $policy->groupName,
            'subscriber_lname' => $self ? $patient->lastName : $policy->subscriberLastName,
            'subscriber_fname' => $self ? $patient->firstName : $policy->subscriberFirstName,
            'subscriber_relationship' => $policy->relationship,
            'subscriber_DOB' => ($self ? $patient->dateOfBirth : $policy->subscriberDateOfBirth)?->format('Y-m-d'),
            'subscriber_sex' => $self ? $patient->sex : $policy->subscriberSex,
            // Gifford sends no subscriber address; the patient's is the best there is.
            'subscriber_street' => $a->street,
            'subscriber_city' => $a->city,
            'subscriber_state' => $a->state,
            'subscriber_postal_code' => $a->postalCode,
            'subscriber_country' => 'USA',
            'accept_assignment' => 'TRUE',
        ];

        $sameDay = QueryUtils::fetchSingleValue(
            'SELECT `id` FROM `insurance_data` WHERE `pid` = ? AND `type` = ? AND `date` = ?',
            'id',
            [$pid, $type, $dos]
        );
        if (is_numeric($sameDay)) {
            QueryUtils::sqlStatementThrowException(
                'UPDATE `insurance_data` SET ' . implode(', ', array_map(static fn (string $c): string => '`' . $c . '` = ?', array_keys($values)))
                . ' WHERE `id` = ?',
                [...array_values($values), (int) $sameDay]
            );
            return;
        }

        QueryUtils::sqlStatementThrowException(
            'UPDATE `insurance_data` SET `date_end` = DATE_SUB(?, INTERVAL 1 DAY)'
            . ' WHERE `pid` = ? AND `type` = ? AND `date_end` IS NULL AND `date` < ?',
            [$dos, $pid, $type, $dos]
        );
        $columns = ['uuid', 'pid', 'type', 'date', ...array_keys($values)];
        QueryUtils::sqlInsert(
            'INSERT INTO `insurance_data` (' . implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', $columns)) . ')'
            . ' VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')',
            [UuidRegistry::getRegistryForTable('insurance_data')->createUuid(), $pid, $type, $dos, ...array_values($values)]
        );
    }

    /**
     * The site's rendering provider with this NPI: an active, authorized user.
     */
    public function findRenderingProvider(string $npi): ?int
    {
        $id = QueryUtils::fetchSingleValue(
            'SELECT `id` FROM `users` WHERE `npi` = ? AND `active` = 1 AND `authorized` = 1 ORDER BY `id` LIMIT 1',
            'id',
            [$npi]
        );

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * The user to name as referring provider: any active user with the NPI, else a new
     * address book entry (external provider) with the file's name and NPI, which is all
     * the claim's referring provider loop needs. Billers complete it with the address
     * book's NPI lookup.
     */
    public function referringProvider(string $npi, string $name): int
    {
        $id = QueryUtils::fetchSingleValue(
            'SELECT `id` FROM `users` WHERE `npi` = ? AND `active` = 1 ORDER BY `authorized` DESC, `id` LIMIT 1',
            'id',
            [$npi]
        );
        if (is_numeric($id)) {
            return (int) $id;
        }
        [$last, $first] = GiffordValues::lastFirst($name);

        return QueryUtils::sqlInsert(
            'INSERT INTO `users` (`uuid`, `username`, `password`, `authorized`, `info`, `source`, `fname`, `lname`, `npi`,'
            . ' `facility`, `see_auth`, `active`, `abook_type`) VALUES (?, \'\', \'\', 0, ?, NULL, ?, ?, ?, \'\', 0, 1, ?)',
            [
                UuidRegistry::getRegistryForTable('users')->createUuid(),
                'Added by the Gifford charge import',
                $first,
                $last,
                $npi,
                'external_provider',
            ]
        );
    }

    /**
     * The encounter (form_encounter.encounter) for this visit and date of service, or null.
     *
     * @return ?array{encounter: int, pos_code: ?string}
     */
    public function findEncounter(int $pid, string $visitNumber, \DateTimeImmutable $dateOfService): ?array
    {
        $row = QueryUtils::querySingleRow(
            'SELECT `encounter`, `pos_code` FROM `form_encounter` WHERE `pid` = ? AND `external_id` = ? AND DATE(`date`) = ?'
            . ' ORDER BY `id` LIMIT 1',
            [$pid, $visitNumber, $dateOfService->format('Y-m-d')]
        );
        if (!is_array($row) || !is_numeric($row['encounter'] ?? null)) {
            return null;
        }
        $pos = $row['pos_code'] ?? null;

        return [
            'encounter' => (int) $row['encounter'],
            'pos_code' => is_numeric($pos) ? sprintf('%02d', (int) $pos) : null,
        ];
    }

    /**
     * This encounter of the patient, when it is still there and dated $dateOfService.
     *
     * @return ?array{encounter: int, pos_code: ?string}
     */
    public function encounterOn(int $pid, int $encounter, \DateTimeImmutable $dateOfService): ?array
    {
        $row = QueryUtils::querySingleRow(
            'SELECT `encounter`, `pos_code` FROM `form_encounter` WHERE `pid` = ? AND `encounter` = ? AND DATE(`date`) = ?'
            . ' ORDER BY `id` LIMIT 1',
            [$pid, $encounter, $dateOfService->format('Y-m-d')]
        );
        if (!is_array($row) || !is_numeric($row['encounter'] ?? null)) {
            return null;
        }
        $pos = $row['pos_code'] ?? null;

        return [
            'encounter' => (int) $row['encounter'],
            'pos_code' => is_numeric($pos) ? sprintf('%02d', (int) $pos) : null,
        ];
    }

    /**
     * Whether claims to the insurance company go out as X12: it has an X12 partner. One
     * without is billed on paper.
     */
    public function isElectronic(int $insuranceCompanyId): bool
    {
        $partner = QueryUtils::fetchSingleValue(
            'SELECT `x12_default_partner_id` FROM `insurance_companies` WHERE `id` = ?',
            'x12_default_partner_id',
            [$insuranceCompanyId]
        );

        return is_numeric($partner) && (int) $partner > 0;
    }

    /**
     * Whether a charge of the encounter has been billed: its claim was generated, or it
     * was marked as cleared.
     */
    public function isBilled(int $pid, int $encounter): bool
    {
        $found = QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS n FROM `billing` WHERE `pid` = ? AND `encounter` = ? AND `activity` = 1 AND `billed` = 1',
            'n',
            [$pid, $encounter]
        );

        return is_numeric($found) && (int) $found > 0;
    }

    /**
     * A new encounter dated $dateOfService, with its forms row, as the New Encounter form saves it.
     */
    public function createEncounter(
        int $pid,
        EncounterRecord $visit,
        \DateTimeImmutable $dateOfService,
        int $providerId,
        int $referringProviderId,
        ?string $placeOfService,
        PostSettings $settings,
    ): int {
        $encounter = QueryUtils::generateId();
        $date = $dateOfService->format('Y-m-d 00:00:00');
        $formId = QueryUtils::sqlInsert(
            'INSERT INTO `form_encounter` (`uuid`, `date`, `reason`, `facility`, `facility_id`, `pid`, `encounter`,'
            . ' `sensitivity`, `pc_catid`, `provider_id`, `billing_facility`, `external_id`, `pos_code`, `class_code`,'
            . ' `referring_provider_id`) VALUES (?, ?, ?, ?, ?, ?, ?, \'normal\', ?, ?, ?, ?, ?, \'AMB\', ?)',
            [
                UuidRegistry::getRegistryForTable('form_encounter')->createUuid(),
                $date,
                'Gifford radiology, ' . $visit->location,
                $settings->facilityName,
                $settings->facilityId,
                $pid,
                $encounter,
                $settings->visitCategoryId,
                $providerId,
                $settings->billingFacilityId,
                $visit->visitNumber,
                $placeOfService === null ? null : (int) $placeOfService,
                $referringProviderId,
            ]
        );
        QueryUtils::sqlInsert(
            'INSERT INTO `forms` (`date`, `encounter`, `form_name`, `form_id`, `pid`, `user`, `groupname`, `authorized`,'
            . ' `formdir`) VALUES (?, ?, \'New Patient Encounter\', ?, ?, ?, \'Default\', 1, \'newpatient\')',
            [$date, $encounter, $formId, $pid, self::IMPORT_USER]
        );

        return $encounter;
    }

    /**
     * Add the diagnoses the encounter doesn't have yet, in order, as the fee sheet does.
     *
     * @param list<string> $diagnoses ICD-10-CM codes with the dot
     */
    public function addDiagnoses(int $pid, int $encounter, array $diagnoses, int $providerId): void
    {
        $have = QueryUtils::fetchTableColumn(
            "SELECT `code` FROM `billing` WHERE `pid` = ? AND `encounter` = ? AND `code_type` = 'ICD10' AND `activity` = 1",
            'code',
            [$pid, $encounter]
        );
        foreach ($diagnoses as $code) {
            if (in_array($code, $have, true)) {
                continue;
            }
            // By dx_code, without the dot: the loader keeps the order file's padding in it and
            // so writes formatted_dx_code "I10.    " for a three-character code, and long_desc
            // keeps the file's line ending.
            $text = QueryUtils::fetchSingleValue(
                'SELECT `long_desc` FROM `icd10_dx_order_code` WHERE `dx_code` = ? AND `active` = 1 ORDER BY `revision` DESC LIMIT 1',
                'long_desc',
                [str_replace('.', '', $code)]
            );
            $this->insertBilling($pid, $encounter, 'ICD10', $code, is_string($text) ? trim($text) : '', $providerId, '', 1, '0.00', '');
            $have[] = $code;
        }
    }

    /** Whether the insurance company is Medicare (Part B), the payer the claims measures apply to. */
    public function isMedicare(int $insuranceCompanyId): bool
    {
        $type = QueryUtils::fetchSingleValue('SELECT `ins_type_code` FROM `insurance_companies` WHERE `id` = ?', 'ins_type_code', [$insuranceCompanyId]);

        return is_numeric($type) && (int) $type === MeasureRules::MEDICARE_TYPE;
    }

    /**
     * The patient's earliest active charge with one of these codes on a day other than this
     * one: its code and date of service; null when there is none.
     *
     * @param list<string> $codes
     * @return ?array{code: string, date: string}
     */
    public function chargeOnAnotherDay(int $pid, array $codes, \DateTimeImmutable $dateOfService): ?array
    {
        if ($codes === []) {
            return null;
        }
        $row = QueryUtils::querySingleRow(
            'SELECT UPPER(b.`code`) AS `code`, DATE(e.`date`) AS `dos` FROM `billing` AS b'
            . ' JOIN `form_encounter` AS e ON e.`pid` = b.`pid` AND e.`encounter` = b.`encounter`'
            . ' WHERE b.`pid` = ? AND b.`activity` = 1 AND UPPER(b.`code`) IN (' . implode(', ', array_fill(0, count($codes), '?')) . ')'
            . ' AND DATE(e.`date`) <> ? ORDER BY e.`date`, b.`id` LIMIT 1',
            [$pid, ...array_map(strtoupper(...), $codes), $dateOfService->format('Y-m-d')]
        );
        if (!is_array($row) || !is_string($row['code'] ?? null) || !is_string($row['dos'] ?? null)) {
            return null;
        }

        return ['code' => $row['code'], 'date' => $row['dos']];
    }

    /**
     * The insurance company's payer ID ('' when it has none).
     */
    public function payerId(int $insuranceCompanyId): string
    {
        $payerId = QueryUtils::fetchSingleValue('SELECT `cms_id` FROM `insurance_companies` WHERE `id` = ?', 'cms_id', [$insuranceCompanyId]);

        return is_string($payerId) ? trim($payerId) : '';
    }

    /**
     * The active insurance company with this payer ID, the oldest when there are several.
     */
    public function companyWithPayerId(string $payerId): ?int
    {
        $id = QueryUtils::fetchSingleValue(
            'SELECT `id` FROM `insurance_companies` WHERE `cms_id` = ? AND `inactive` = 0 ORDER BY `id` LIMIT 1',
            'id',
            [$payerId]
        );

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * Whether the insurance company has an address a claim can carry: street, city, state
     * and a zip of at least five digits.
     */
    public function companyHasAddress(int $insuranceCompanyId): bool
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT `line1`, `city`, `state`, `zip` FROM `addresses` WHERE `foreign_id` = ? ORDER BY `id`',
            [$insuranceCompanyId]
        );
        foreach ($rows as $row) {
            $filled = array_filter(
                [$row['line1'] ?? null, $row['city'] ?? null, $row['state'] ?? null],
                static fn (mixed $value): bool => is_string($value) && trim($value) !== ''
            );
            $zip = is_string($row['zip'] ?? null) ? preg_replace('/\D/', '', $row['zip']) : '';
            if (count($filled) === 3 && strlen((string) $zip) >= 5) {
                return true;
            }
        }

        return false;
    }

    /**
     * Give the patient's policy of that rank in effect on $dateOfService the Secondary
     * Medicare Type, unless it has one (a person's choice stays).
     */
    public function fillSecondaryMedicareType(int $pid, int $rank, \DateTimeImmutable $dateOfService, string $medicareType): void
    {
        $type = self::POLICY_TYPES[$rank] ?? null;
        if ($type === null) {
            throw new \LogicException('Policy rank must be 1, 2 or 3');
        }
        $dos = $dateOfService->format('Y-m-d');
        $id = QueryUtils::fetchSingleValue(
            'SELECT `id` FROM `insurance_data` WHERE `pid` = ? AND `type` = ?'
            . ' AND (`date` IS NULL OR `date` <= ?) AND (`date_end` IS NULL OR `date_end` >= ?)'
            . ' ORDER BY `date` DESC LIMIT 1',
            'id',
            [$pid, $type, $dos, $dos]
        );
        if (!is_numeric($id)) {
            return;
        }
        QueryUtils::sqlStatementThrowException(
            "UPDATE `insurance_data` SET `policy_type` = ? WHERE `id` = ? AND COALESCE(`policy_type`, '') = ''",
            [$medicareType, (int) $id]
        );
    }

    /**
     * The insurance company's claim filing indicator (WC, AM, MB ...), '' when its type has none.
     */
    public function claimType(int $insuranceCompanyId): string
    {
        $type = QueryUtils::fetchSingleValue(
            'SELECT t.`claim_type` FROM `insurance_companies` AS c JOIN `insurance_type_codes` AS t ON t.`id` = c.`ins_type_code` WHERE c.`id` = ?',
            'claim_type',
            [$insuranceCompanyId]
        );

        return is_string($type) ? $type : '';
    }

    /**
     * The encounter's Misc Billing Options form, as a biller would fill it in: for an
     * accident claim the cause, and box 15 "Accident" (439) with the accident date when
     * the file gave one (the auto accident state stays blank: the file has none); and the
     * prior authorization number when the file gave one; for an inpatient visit the
     * admission date as Hospitalization date from, which the 837P sends as DTP*435. The
     * discharge date is left off: the 837P writes its qualifier as 96, not 096.
     *
     * @param ?AccidentOptions $accident null when the visit is not an accident claim
     * @param string $priorAuthorization '' when there is none
     * @param ?\DateTimeImmutable $admitted the inpatient admission date; null when not inpatient
     */
    public function addBillingOptions(
        int $pid,
        int $encounter,
        ?AccidentOptions $accident,
        string $priorAuthorization,
        ?\DateTimeImmutable $admitted = null,
    ): void {
        $date = $accident?->accidentDate?->format('Y-m-d');
        $formId = QueryUtils::sqlInsert(
            'INSERT INTO `form_misc_billing_options` (`date`, `pid`, `user`, `groupname`, `authorized`, `activity`,'
            . ' `employment_related`, `auto_accident`, `accident_state`, `other_accident`, `box_15_date_qual`,'
            . ' `date_initial_treatment`, `prior_auth_number`, `hospitalization_date_from`, `encounter`)'
            . ' VALUES (NOW(), ?, ?, \'Default\', 1, 1, ?, ?, \'\', ?, ?, ?, ?, ?, ?)',
            [
                $pid,
                self::IMPORT_USER,
                $accident?->employmentRelated === true ? 1 : 0,
                $accident?->autoAccident === true ? 1 : 0,
                $accident?->otherAccident === true ? 1 : 0,
                $date === null ? null : '439',
                $date,
                $priorAuthorization === '' ? null : $priorAuthorization,
                $admitted?->format('Y-m-d'),
                $encounter,
            ]
        );
        QueryUtils::sqlInsert(
            'INSERT INTO `forms` (`date`, `encounter`, `form_name`, `form_id`, `pid`, `user`, `groupname`, `authorized`,'
            . ' `formdir`) VALUES (NOW(), ?, \'Misc Billing Options\', ?, ?, ?, \'Default\', 1, \'misc_billing_options\')',
            [$encounter, $formId, $pid, self::IMPORT_USER]
        );
    }

    /**
     * Whether the encounter already has a prior authorization number on a Misc Billing
     * Options form: the one Gifford sent with the visit's first charge, or one a person typed.
     * ACT111 there, as earlier versions stored it, is not a number.
     */
    public function hasPriorAuthorization(int $pid, int $encounter): bool
    {
        $numbers = QueryUtils::fetchTableColumn(
            'SELECT m.`prior_auth_number` FROM `forms` AS f JOIN `form_misc_billing_options` AS m ON m.`id` = f.`form_id`'
            . " WHERE f.`pid` = ? AND f.`encounter` = ? AND f.`formdir` = 'misc_billing_options' AND f.`deleted` = 0"
            . ' AND m.`prior_auth_number` IS NOT NULL',
            'prior_auth_number',
            [$pid, $encounter]
        );
        foreach ($numbers as $number) {
            if (is_string($number) && PriorAuthorization::forForm($number) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Makes the encounter's referring provider its ordering provider too, when it has
     * none: the claim then names the provider on each service line (loop 2420E, NM1*DK)
     * as well as in the claim's referring provider loop.
     */
    public function orderingProviderFromReferrer(int $pid, int $encounter): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `form_encounter` SET `ordering_provider_id` = `referring_provider_id`'
            . ' WHERE `pid` = ? AND `encounter` = ? AND COALESCE(`ordering_provider_id`, 0) = 0'
            . ' AND COALESCE(`referring_provider_id`, 0) > 0',
            [$pid, $encounter]
        );
    }

    /**
     * The procedure line, unbilled, so it shows in the Billing Manager.
     *
     * @param list<string> $diagnoses pointed to by the line, already cut to the two a charge takes
     * @return int billing.id
     */
    public function addCharge(int $pid, int $encounter, ChargeRecord $charge, PricedCharge $priced, int $providerId, array $diagnoses): int
    {
        $justify = implode('', array_map(static fn (string $dx): string => 'ICD10|' . $dx . ':', $diagnoses));

        return $this->insertBilling(
            $pid,
            $encounter,
            $charge->codeType,
            $charge->code,
            $priced->codeText,
            $providerId,
            $priced->modifier,
            $charge->units,
            $priced->fee($charge->units),
            $justify,
        );
    }

    /**
     * Whether the patient has a policy with an insurance company in effect that day,
     * at any level.
     */
    public function hasInsuranceOn(int $pid, \DateTimeImmutable $day): bool
    {
        $date = $day->format('Y-m-d');
        return QueryUtils::fetchRecords(
            'SELECT 1 FROM `insurance_data` WHERE `pid` = ? AND `provider` IS NOT NULL AND `provider` NOT IN (\'\', \'0\')'
            . ' AND (`date` IS NULL OR `date` <= ?) AND (`date_end` IS NULL OR `date_end` >= ?) LIMIT 1',
            [$pid, $date, $date]
        ) !== [];
    }

    /**
     * Marks the encounter's unbilled charges as billed with no claim, as Mark as Cleared
     * in the Billing Manager does (BillingUtilities::updateClaim with status 2 and no
     * payer): the charges are billed today to payer 0 and the encounter gets a claims
     * row saying so. For a self pay visit, which has nobody to send a claim to; the
     * balance is the patient's and goes out on a statement.
     */
    public function markBilledWithoutClaim(int $pid, int $encounter): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `billing` SET `billed` = 1, `bill_date` = NOW(), `payer_id` = 0'
            . ' WHERE `pid` = ? AND `encounter` = ? AND `activity` = 1 AND `billed` = 0',
            [$pid, $encounter]
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `claims` (`patient_id`, `encounter_id`, `version`, `payer_id`, `status`, `payer_type`, `bill_time`, `submitted_claim`)'
            . ' SELECT ?, ?, IFNULL(MAX(`version`), 0) + 1, 0, 2, 0, NOW(), \'\' FROM `claims` WHERE `patient_id` = ? AND `encounter_id` = ?',
            [$pid, $encounter, $pid, $encounter]
        );
    }

    /**
     * A quality measure G-code beside the charge: no fee, the coder as the user.
     *
     * @param list<string> $diagnoses the charge's, already cut to two
     */
    public function addMeasureCode(int $pid, int $encounter, string $code, int $providerId, array $diagnoses, int $userId): int
    {
        $justify = implode('', array_map(static fn (string $dx): string => 'ICD10|' . $dx . ':', $diagnoses));

        return $this->insertBilling($pid, $encounter, 'HCPCS', $code, Measure::codeText($code), $providerId, '', 1, '0.00', $justify, $userId > 0 ? $userId : null);
    }

    private function insertBilling(
        int $pid,
        int $encounter,
        string $codeType,
        string $code,
        string $codeText,
        int $providerId,
        string $modifier,
        int $units,
        string $fee,
        string $justify,
        ?int $userId = null,
    ): int {
        return QueryUtils::sqlInsert(
            // ndc_info is '' as the fee sheet saves it; the fee sheet's justify popup fails on NULL.
            'INSERT INTO `billing` (`date`, `encounter`, `code_type`, `code`, `code_text`, `pid`, `authorized`, `user`,'
            . ' `groupname`, `activity`, `billed`, `provider_id`, `modifier`, `units`, `fee`, `ndc_info`, `justify`, `pricelevel`)'
            . ' VALUES (NOW(), ?, ?, ?, ?, ?, 1, ?, \'Default\', 1, 0, ?, ?, ?, ?, \'\', ?, ?)',
            [$encounter, $codeType, $code, $codeText, $pid, $userId, $providerId, $modifier, $units, $fee, $justify, PriceBook::PRICE_LEVEL]
        );
    }
}
