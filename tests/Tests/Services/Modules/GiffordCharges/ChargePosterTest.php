<?php

/**
 * Database tests for posting staged Gifford charge lines.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\GiffordCharges;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Billing\GiffordClaimRules;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Billing\PostedLineReferrers;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Dx\DxDecision;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Dx\DxRepository;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Dx\DxRule;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Dx\ExamLists;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Dx\PendingDx;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Measure\AddendumRequest;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Measure\Measure;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Measure\MeasureRepository;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Measure\MeasureSuggestion;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Parse\ChargeRowParser;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Payer\PayerMap;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\AddOnCodes;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\ChargeLineRepository;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\ChargePoster;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\Corrections;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\HoldCodes;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\MergeSkip;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\PostResult;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\PostSettings;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\PriceBook;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\RailroadMedicare;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\SameDayMerge;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\SameDayMerger;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\SiteWriter;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\VaCommunityCare;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Reader\RawRow;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Review\HeldLine;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Review\ReviewRepository;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Stage\ChargeBatchRepository;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Stage\StagedLine;
use Composer\Autoload\ClassLoader;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Billing\X125010837P;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Billing\Claim837PRulesEvent;
use OpenEMR\Services\Utils\SQLUpgradeService;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Twig\Loader\FilesystemLoader;

class ChargePosterTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-gifford-charges';

    private const NOW = '2026-10-22 10:00:00';

    /** Makes this run's rows unique, so rows left by an aborted run can't match. */
    private string $token = '';

    private string $mrn = '';

    private string $renderingNpi = '';

    private string $referringNpi = '';

    /** The referring provider of a second visit the same day. */
    private string $otherReferringNpi = '';

    /** Another radiologist, who reads the second visit in the claim test. */
    private string $otherRenderingNpi = '';

    private int $partnerId = 0;

    /** A CPT-shaped code that exists only for this test, priced with 26. */
    private string $code = '';

    /** Priced only without a modifier. */
    private string $bareCode = '';

    private string $payer = '';

    private int $facilityId = 0;

    private int $providerId = 0;

    private int $companyId = 0;
    private int $paperCompanyId = 0;

    /** @var list<int> */
    private array $codeIds = [];

    /** @var list<int> */
    private array $batchIds = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
        }
        $loader->addPsr4('Cmsvt\\OpenEMR\\Modules\\GiffordCharges\\', self::root() . self::MODULE_DIR . '/src/');

        // Also when the tables are from before the newest column: table.sql adds what is missing.
        if (
            !QueryUtils::existsTable('gifford_patient_payer')
            || QueryUtils::fetchRecords("SHOW COLUMNS FROM `gifford_charge_line` LIKE 'unique_id'") === []
            || !QueryUtils::existsTable('gifford_dx_exam')
            || QueryUtils::fetchRecords("SHOW COLUMNS FROM `gifford_dx_exam` LIKE 'requires'") === []
        ) {
            $install = new SQLUpgradeService();
            $install->setRenderOutputToScreen(false);
            $install->setThrowExceptionOnError(true);
            $install->upgradeFromSqlFile('table.sql', self::root() . self::MODULE_DIR);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = strtoupper(bin2hex(random_bytes(4)));
        $digits = substr((string) hexdec(substr($this->token, 0, 7)), 0, 6);
        $this->mrn = 'MRT' . $this->token;
        $this->renderingNpi = '9' . str_pad($digits, 9, '1');
        $this->referringNpi = '8' . str_pad($digits, 9, '2');
        $this->otherReferringNpi = '7' . str_pad($digits, 9, '3');
        $this->otherRenderingNpi = '6' . str_pad($digits, 9, '4');
        $this->code = 'T' . substr($this->token, 0, 4);
        $this->bareCode = 'U' . substr($this->token, 0, 4);
        $this->payer = 'PAY' . $this->token;

        $this->facilityId = QueryUtils::sqlInsert(
            "INSERT INTO `facility` (`name`, `billing_location`, `service_location`, `pos_code`) VALUES (?, 1, 1, 22)",
            ['Reading ' . $this->token]
        );
        $this->providerId = QueryUtils::sqlInsert(
            "INSERT INTO `users` (`username`, `password`, `authorized`, `active`, `fname`, `lname`, `npi`, `facility_id`)"
            . " VALUES (?, '', 1, 1, 'Ray', 'Reader', ?, ?)",
            ['reader' . strtolower($this->token), $this->renderingNpi, $this->facilityId]
        );
        $this->companyId = QueryUtils::generateId();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `ins_type_code`) VALUES (?, ?, '12345', 17)",
            [$this->companyId, 'Payer ' . $this->token]
        );
        $this->giveAddress($this->companyId);
        (new PayerMap())->set($this->payer, $this->companyId, new \DateTimeImmutable(self::NOW));
        $this->price($this->code, '26', '125.50');
        $this->price($this->code, '', '300.00');
        $this->price($this->bareCode, '', '80.00');
    }

    protected function tearDown(): void
    {
        $pids = QueryUtils::fetchTableColumn('SELECT `pid` FROM `patient_data` WHERE `pubpid` LIKE ?', 'pid', ['MRT' . $this->token . '%']);
        foreach ($pids as $pid) {
            $contactIds = QueryUtils::fetchTableColumn(
                "SELECT `id` FROM `contact` WHERE `foreign_table_name` = 'patient_data' AND `foreign_id` = ?",
                'id',
                [$pid]
            );
            foreach ($contactIds as $contactId) {
                QueryUtils::sqlStatementThrowException(
                    'DELETE FROM `addresses` WHERE `id` IN (SELECT `address_id` FROM `contact_address` WHERE `contact_id` = ?)',
                    [$contactId]
                );
                QueryUtils::sqlStatementThrowException('DELETE FROM `contact_address` WHERE `contact_id` = ?', [$contactId]);
                QueryUtils::sqlStatementThrowException('DELETE FROM `contact` WHERE `id` = ?', [$contactId]);
            }
            QueryUtils::sqlStatementThrowException('DELETE FROM `claims` WHERE `patient_id` = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `ar_activity` WHERE `pid` = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `form_misc_billing_options` WHERE `pid` = ?', [$pid]);
            foreach (['billing', 'forms', 'form_encounter', 'insurance_data', 'employer_data', 'patient_data'] as $table) {
                QueryUtils::sqlStatementThrowException('DELETE FROM `' . $table . '` WHERE `pid` = ?', [$pid]);
            }
        }
        foreach ($this->batchIds as $id) {
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `gifford_measure` WHERE `line_id` IN (SELECT `id` FROM `gifford_charge_line` WHERE `batch_id` = ?)',
                [$id]
            );
            QueryUtils::sqlStatementThrowException('DELETE FROM `gifford_charge_line` WHERE `batch_id` = ?', [$id]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `gifford_charge_batch` WHERE `id` = ?', [$id]);
        }
        foreach ($this->codeIds as $id) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `prices` WHERE `pr_id` = ?', [$id]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `codes` WHERE `id` = ?', [$id]);
        }
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM `users` WHERE `npi` IN (?, ?, ?, ?)',
            [$this->renderingNpi, $this->referringNpi, $this->otherReferringNpi, $this->otherRenderingNpi]
        );
        if ($this->partnerId > 0) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `x12_partners` WHERE `id` = ?', [$this->partnerId]);
        }
        foreach (array_filter([$this->companyId, $this->paperCompanyId]) as $companyId) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `addresses` WHERE `foreign_id` = ?', [$companyId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `insurance_companies` WHERE `id` = ?', [$companyId]);
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM `gifford_payer_map` WHERE `mnemonic` LIKE ?', ['%' . $this->token]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `gifford_patient_payer` WHERE `member_id` LIKE ?', ['%' . $this->token]);
        if (QueryUtils::existsTable('gifford_dx_exam')) {
            $examIds = QueryUtils::fetchTableColumn('SELECT `id` FROM `gifford_dx_exam` WHERE `name` LIKE ?', 'id', ['%' . $this->token]);
            foreach ($examIds as $examId) {
                QueryUtils::sqlStatementThrowException('DELETE FROM `gifford_dx_exam_code` WHERE `exam_id` = ?', [$examId]);
                QueryUtils::sqlStatementThrowException('DELETE FROM `gifford_dx_exam` WHERE `id` = ?', [$examId]);
            }
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM `facility` WHERE `id` = ?', [$this->facilityId]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `icd10_dx_order_code` WHERE `short_desc` = ?', ['Test ' . $this->token]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `gifford_cci_edit` WHERE `column1` IN (?, ?)', [$this->code, $this->bareCode]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `gifford_dx` WHERE `accession` LIKE ?', ['%' . $this->token]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `gifford_measure_suggestion` WHERE `accession` LIKE ?', ['%' . $this->token]);
        parent::tearDown();
    }

    public function testACleanLinePostsPatientPolicyEncounterAndCharge(): void
    {
        [$lineId] = $this->stage([$this->row(['chg_units' => '2', 'chg_mod1' => 'RT'])]);

        $result = $this->post();

        // Counts cover every pending line in the database; the assertions on this test's
        // own lines are what matter.
        $this->assertSame([1, 1, 1], [$result->posted, $result->encountersCreated, $result->patientsCreated]);
        $line = $this->line($lineId);
        $this->assertSame(['posted', '[]'], [$line['status'], $line['problems_json']]);

        $patient = QueryUtils::querySingleRow('SELECT * FROM `patient_data` WHERE `pubpid` = ?', [$this->mrn]);
        $this->assertIsArray($patient);
        $this->assertSame(self::text($patient['pid']), self::text($line['pid']));
        $this->assertSame(['Testpatient', 'Ann', '1964-03-25', 'Female'], [$patient['lname'], $patient['fname'], $patient['DOB'], $patient['sex']]);

        $policy = QueryUtils::querySingleRow('SELECT * FROM `insurance_data` WHERE `pid` = ?', [$line['pid']]);
        $this->assertIsArray($policy);
        $this->assertSame(
            ['primary', (string) $this->companyId, '38097', '2026-08-20', 'self', 'Testpatient'],
            [$policy['type'], self::text($policy['provider']), $policy['policy_number'], $policy['date'], $policy['subscriber_relationship'], $policy['subscriber_lname']]
        );

        $encounter = QueryUtils::querySingleRow('SELECT * FROM `form_encounter` WHERE `pid` = ? AND `encounter` = ?', [$line['pid'], $line['encounter']]);
        $this->assertIsArray($encounter);
        $this->assertSame(
            ['2026-08-20 00:00:00', 'GH-' . $this->token, '50', (string) $this->facilityId, (string) $this->facilityId, (string) $this->providerId],
            [$encounter['date'], $encounter['external_id'], self::text($encounter['pos_code']), self::text($encounter['facility_id']), self::text($encounter['billing_facility']), self::text($encounter['provider_id'])]
        );
        $referrer = QueryUtils::querySingleRow('SELECT * FROM `users` WHERE `id` = ?', [$encounter['referring_provider_id']]);
        $this->assertIsArray($referrer);
        $this->assertSame(['Sender', 'Sue', $this->referringNpi, '0', 'external_provider'], [$referrer['lname'], $referrer['fname'], $referrer['npi'], self::text($referrer['authorized']), $referrer['abook_type']]);
        $this->assertCount(1, QueryUtils::fetchRecords("SELECT 1 FROM `forms` WHERE `encounter` = ? AND `formdir` = 'newpatient'", [$line['encounter']]));

        $billing = QueryUtils::fetchRecords(
            'SELECT `code_type`, `code`, `modifier`, `units`, `fee`, `justify`, `billed`, `activity`, `provider_id`, `ndc_info`'
            . ' FROM `billing` WHERE `encounter` = ? ORDER BY `id`',
            [$line['encounter']]
        );
        $this->assertSame([
            ['ICD10', 'I50.20', '', '1', '0.00', '', '0', '1', (string) $this->providerId, ''],
            ['ICD10', 'Z95.811', '', '1', '0.00', '', '0', '1', (string) $this->providerId, ''],
            ['CPT4', $this->code, '26:RT', '2', '251.00', 'ICD10|I50.20:ICD10|Z95.811:', '0', '1', (string) $this->providerId, ''],
        ], array_map(static fn (array $r): array => array_values(array_map(self::text(...), $r)), $billing));

        $this->assertSame(0, $this->post()->posted, 'a posted line is not posted again');
    }

    public function testDiagnosesGetTheCodeSetsDescriptionAsTheLoaderStoresIt(): void
    {
        // Made-up codes, stored as core's ICD-10 loader stores them: dx_code padded to the
        // order file's width (so a three-character code gets a dotted, padded
        // formatted_dx_code) and long_desc with the file's line ending.
        $three = 'U8' . $this->token[0];
        $longer = $three . '.' . substr($this->token, 1, 2);
        foreach ([[$three, 'Three character test'], [str_replace('.', '', $longer), 'Longer test']] as [$code, $text]) {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO `icd10_dx_order_code` (`dx_code`, `formatted_dx_code`, `valid_for_coding`, `short_desc`, `long_desc`, `active`, `revision`)'
                . " VALUES (?, ?, '1', ?, ?, 1, 1)",
                [
                    str_pad($code, 7),
                    str_pad(substr($code, 0, 3) . '.' . substr($code, 3), 10),
                    'Test ' . $this->token,
                    $text . "\r\n",
                ]
            );
        }
        [$lineId] = $this->stage([$this->row(['enc_dx_codes' => $three . ',' . $longer])]);

        $this->post();

        $this->assertSame(
            [[$three, 'Three character test'], [$longer, 'Longer test']],
            array_map(
                static fn (array $r): array => array_values(array_map(self::text(...), $r)),
                QueryUtils::fetchRecords(
                    "SELECT `code`, `code_text` FROM `billing` WHERE `encounter` = ? AND `code_type` = 'ICD10' ORDER BY `id`",
                    [$this->line($lineId)['encounter']]
                )
            )
        );
    }

    public function testASelfPayVisitIsMarkedBilledWithNoClaimAndAVisitWithNoPayerNamedIsNot(): void
    {
        [$selfPay, $noPayer] = $this->stage([
            $this->row(['ins1_mnemonic' => 'SP', 'ins1_payer_name' => 'SELF PAY']),
            $this->row([
                // Another day, so the same code is not taken for a repeat procedure.
                'encounter_num' => 'GN-' . $this->token,
                'enc_admit_date' => '08/21/2026',
                'chg_dos' => '08/21/2026',
                'chg_accession' => 'N' . $this->token,
                'ins1_mnemonic' => '',
                'ins1_payer_name' => '',
            ]),
        ]);

        $this->post();

        $cleared = $this->line($selfPay);
        $waiting = $this->line($noPayer);
        $this->assertSame(['posted', 'posted'], [$cleared['status'], $waiting['status']]);
        $this->assertNotSame(self::text($cleared['encounter']), self::text($waiting['encounter']));
        $this->assertSame([], QueryUtils::fetchRecords('SELECT 1 FROM `insurance_data` WHERE `pid` = ?', [$cleared['pid']]), 'self pay adds no policy');

        // Self pay: every charge row of the visit is billed today, to no payer, and the
        // encounter has the claims row Mark as Cleared would have written.
        $billing = QueryUtils::fetchRecords(
            'SELECT `billed`, `payer_id`, `bill_date` IS NOT NULL AS `dated` FROM `billing` WHERE `encounter` = ? AND `activity` = 1',
            [$cleared['encounter']]
        );
        $this->assertCount(3, $billing);
        foreach ($billing as $row) {
            $this->assertSame(['1', '0', '1'], array_values(array_map(self::text(...), $row)));
        }
        $claims = QueryUtils::fetchRecords(
            'SELECT `version`, `status`, `payer_id`, `payer_type`, `bill_time` IS NOT NULL AS `timed` FROM `claims` WHERE `patient_id` = ? AND `encounter_id` = ?',
            [$cleared['pid'], $cleared['encounter']]
        );
        $this->assertSame([['1', '2', '0', '0', '1']], array_map(static fn (array $r): array => array_values(array_map(self::text(...), $r)), $claims));

        // No payer named is not self pay: the charges wait in the Billing Manager.
        $unbilled = QueryUtils::fetchTableColumn('SELECT `billed` FROM `billing` WHERE `encounter` = ? AND `activity` = 1', 'billed', [$waiting['encounter']]);
        $this->assertSame(['0', '0', '0'], array_map(self::text(...), $unbilled));
        $this->assertSame([], QueryUtils::fetchRecords('SELECT 1 FROM `claims` WHERE `patient_id` = ? AND `encounter_id` = ?', [$waiting['pid'], $waiting['encounter']]));
    }

    public function testASelfPayVisitOfAPatientInsuredThatDayIsLeftForAPerson(): void
    {
        // The insured visit gives the patient a policy from 08/20; Gifford sends the
        // next day's visit as self pay.
        [$insured, $selfPay] = $this->stage([
            $this->row(),
            $this->row([
                'encounter_num' => 'GS-' . $this->token,
                'enc_admit_date' => '08/21/2026',
                'chg_dos' => '08/21/2026',
                'chg_accession' => 'S' . $this->token,
                'ins1_mnemonic' => 'SP',
                'ins1_payer_name' => 'SELF PAY',
            ]),
        ]);

        $this->post();

        $line = $this->line($selfPay);
        $this->assertSame(['posted', 'posted'], [$this->line($insured)['status'], $line['status']]);
        $unbilled = QueryUtils::fetchTableColumn('SELECT `billed` FROM `billing` WHERE `encounter` = ? AND `activity` = 1', 'billed', [$line['encounter']]);
        $this->assertSame(['0', '0', '0'], array_map(self::text(...), $unbilled));
        $this->assertSame([], QueryUtils::fetchRecords('SELECT 1 FROM `claims` WHERE `patient_id` = ? AND `encounter_id` = ?', [$line['pid'], $line['encounter']]));
    }

    public function testAnAccidentVisitGetsItsMiscBillingOptionsAndAnotherVisitGetsNone(): void
    {
        [$workComp, $plain] = $this->stage([
            $this->row(['enc_workcomp' => 'Y', 'enc_accident_date' => '08/01/2026']),
            $this->row([
                // Another day, so the same code is not taken for a repeat procedure.
                'encounter_num' => 'GP-' . $this->token,
                'enc_admit_date' => '08/21/2026',
                'chg_dos' => '08/21/2026',
                'chg_accession' => 'P' . $this->token,
            ]),
        ]);

        $this->post();

        $accident = $this->line($workComp);
        $other = $this->line($plain);
        $this->assertSame(['posted', 'posted'], [$accident['status'], $other['status']]);

        // The form the 837P reads: one row, linked to the encounter as a saved form is.
        $options = QueryUtils::fetchRecords(
            'SELECT m.`employment_related`, m.`auto_accident`, m.`other_accident`, m.`accident_state`, m.`box_15_date_qual`,'
            . ' m.`date_initial_treatment`, m.`pid`, f.`form_name`, f.`deleted`'
            . ' FROM `forms` AS f JOIN `form_misc_billing_options` AS m ON m.`id` = f.`form_id`'
            . " WHERE f.`encounter` = ? AND f.`formdir` = 'misc_billing_options'",
            [$accident['encounter']]
        );
        $this->assertSame(
            [['1', '0', '0', '', '439', '2026-08-01', self::text($accident['pid']), 'Misc Billing Options', '0']],
            array_map(static fn (array $r): array => array_values(array_map(self::text(...), $r)), $options)
        );

        $this->assertSame([], QueryUtils::fetchRecords(
            "SELECT 1 FROM `forms` WHERE `encounter` = ? AND `formdir` = 'misc_billing_options'",
            [$other['encounter']]
        ));
    }

    public function testAnInpatientVisitGetsItsAdmissionDateOnTheClaim(): void
    {
        $this->billElectronically();
        [$inpatient] = $this->stage([
            $this->row(['chg_pos' => '21', 'enc_admit_date' => '08/18/2026', 'enc_discharge_date' => '08/22/2026']),
        ]);

        $this->post();

        $line = $this->line($inpatient);
        $this->assertSame('posted', self::text($line['status']));
        $this->assertSame(
            [['2026-08-18', '']],
            array_map(static fn (array $r): array => array_values(array_map(self::text(...), $r)), QueryUtils::fetchRecords(
                "SELECT m.`hospitalization_date_from`, COALESCE(m.`hospitalization_date_to`, '') AS hospitalization_date_to"
                . ' FROM `forms` AS f JOIN `form_misc_billing_options` AS m ON m.`id` = f.`form_id`'
                . " WHERE f.`encounter` = ? AND f.`formdir` = 'misc_billing_options' AND f.`deleted` = 0",
                [$line['encounter']]
            )),
            'the admission date, and no discharge date: the 837P writes its qualifier as 96'
        );
        $segments = $this->claimSegments(self::int($line['pid']), self::int($line['encounter']));
        $this->assertContains('DTP*435*D8*20260818', $segments);
        $this->assertSame([], array_values(array_filter($segments, static fn (string $s): bool => str_starts_with($s, 'DTP*96*'))));
    }

    public function testAVisitWithAPriorAuthorizationGetsItOnItsMiscBillingOptions(): void
    {
        [$authorized, $workComp, $tooLong] = $this->stage([
            $this->row(['enc_auth_num' => ' A123456789 ']),
            $this->row([
                // Other days, so the same code is not taken for a repeat procedure.
                'encounter_num' => 'GW-' . $this->token,
                'enc_admit_date' => '08/21/2026',
                'chg_dos' => '08/21/2026',
                'chg_accession' => 'W' . $this->token,
                'enc_workcomp' => 'Y',
                'enc_accident_date' => '08/01/2026',
                'enc_auth_num' => 'WC998877',
            ]),
            $this->row([
                'encounter_num' => 'GL-' . $this->token,
                'enc_admit_date' => '08/22/2026',
                'chg_dos' => '08/22/2026',
                'chg_accession' => 'L' . $this->token,
                'enc_auth_num' => '123456789012345678901',
            ]),
        ]);

        $this->post();

        $options = static fn (array $line): array => array_map(
            static fn (array $r): array => array_values(array_map(self::text(...), $r)),
            QueryUtils::fetchRecords(
                'SELECT m.`prior_auth_number`, m.`employment_related`, m.`auto_accident`, m.`other_accident`,'
                . ' m.`box_15_date_qual`, m.`date_initial_treatment`'
                . ' FROM `forms` AS f JOIN `form_misc_billing_options` AS m ON m.`id` = f.`form_id`'
                . " WHERE f.`encounter` = ? AND f.`formdir` = 'misc_billing_options'",
                [$line['encounter']]
            )
        );
        $plain = $this->line($authorized);
        $accident = $this->line($workComp);
        $long = $this->line($tooLong);
        $this->assertSame(['posted', 'posted', 'posted'], [$plain['status'], $accident['status'], $long['status']]);
        $this->assertSame([['A123456789', '0', '0', '0', '', '']], $options($plain), 'the number alone, no accident cause');
        $this->assertSame([['WC998877', '1', '0', '0', '439', '2026-08-01']], $options($accident), 'one form for both');
        $this->assertSame([], $options($long), 'a number the form cannot hold is left for a person');
    }

    public function testABcbsvtOutpatientChargeOnThePriorApprovalListIsHeldForItsAuthorizationNumber(): void
    {
        $bcbsvt = 'BCBSVT' . $this->token;
        (new PayerMap())->set($bcbsvt, $this->companyId, new \DateTimeImmutable(self::NOW));
        $this->price('70553', '26', '210.00');
        $this->price('72148', '26', '150.00');
        // Each on its own visit and day, so no line is taken for a repeat procedure.
        [$none, $other, $authorized, $stateEmployee, $emergency] = $this->stage([
            $this->bcbsvtRow($bcbsvt, 'N', '08/20/2026'),
            // The same visit's code that is not on the list waits with it: the visit posts whole.
            $this->bcbsvtRow($bcbsvt, 'N', '08/20/2026', ['chg_cpt' => $this->code, 'chg_accession' => 'O' . $this->token]),
            $this->bcbsvtRow($bcbsvt, 'A', '08/21/2026', ['enc_auth_num' => '123456789']),
            $this->bcbsvtRow($bcbsvt, 'S', '08/22/2026', ['ins1_member_id' => 'FVT' . $this->token]),
            $this->bcbsvtRow($bcbsvt, 'E', '08/23/2026', ['chg_pos' => '23']),
        ]);

        $this->assertSame(3, $this->post()->posted);
        $this->assertSame(
            ['held', 'held', 'posted', 'posted', 'posted'],
            array_map(fn (int $id): string => self::text($this->line($id)['status']), [$none, $other, $authorized, $stateEmployee, $emergency])
        );
        $this->assertWaitsForItsVisit($other, 1);
        $this->assertSame(
            ['prior approval: BCBSVT asks for prior approval of CPT4 70553 for an outpatient and the visit has no authorization number;'
                . " when primary care ordered it Vermont's Act 111 asks for none: post it anyway and the claim names the ordering"
                . ' provider on the line. Otherwise ask Gifford for the number, post it anyway and put the number on the'
                . " encounter's Misc Billing Options, or skip it"],
            $this->problems($none)
        );
        // Without a number the claim names the ordering provider on its lines (Act 111),
        // whatever the member's plan or the place of service; with one it does not.
        $this->assertSame(
            [false, true, true],
            array_map($this->ordererIsReferrer(...), [$authorized, $stateEmployee, $emergency])
        );
        $this->assertSame(0, $this->post()->posted, 'it stays held on the next run');

        // A later file adds an exam to the visit that came with a number: the encounter has it.
        // (An exam with no NCCI edit against the first: a pair would wait for a person.)
        [$later] = $this->stage([$this->bcbsvtRow($bcbsvt, 'A', '08/21/2026', ['chg_cpt' => '72148', 'chg_accession' => 'L' . $this->token])]);
        $this->assertSame(1, $this->post()->posted);
        $this->assertSame('posted', $this->line($later)['status']);
        $this->assertSame($this->line($authorized)['encounter'], $this->line($later)['encounter']);
        $this->assertFalse($this->ordererIsReferrer($later));

        // A person posts the held one anyway, to put the number on the encounter: the
        // visit's other line posts with it, on one encounter.
        QueryUtils::sqlStatementThrowException('UPDATE `gifford_charge_line` SET `released` = 1 WHERE `id` = ?', [$none]);
        $this->assertSame(2, $this->post()->posted);
        $this->assertSame(['posted', 'posted'], [$this->line($none)['status'], $this->line($other)['status']]);
        $this->assertSame($this->line($other)['encounter'], $this->line($none)['encounter']);
        $this->assertTrue($this->ordererIsReferrer($none), 'posted anyway, the claim names the ordering provider');
    }

    public function testAct111InPlaceOfTheNumberSendsTheOrderingProviderInstead(): void
    {
        $bcbsvt = 'BCBSVT' . $this->token;
        (new PayerMap())->set($bcbsvt, $this->companyId, new \DateTimeImmutable(self::NOW));
        (new PayerMap())->set('BCBSVTADV', $this->companyId, new \DateTimeImmutable(self::NOW));
        $this->price('70553', '26', '210.00');
        $this->price('72148', '26', '150.00');
        $this->billElectronically();
        [$covered, $advantage] = $this->stage([
            $this->bcbsvtRow($bcbsvt, 'C', '08/20/2026', ['enc_auth_num' => 'ACT111']),
            $this->bcbsvtRow('BCBSVTADV', 'V', '08/21/2026', ['enc_auth_num' => 'ACT111']),
        ]);

        $this->post();

        $line = $this->line($covered);
        $this->assertSame('posted', $line['status'], 'Gifford said why there is no number');
        $this->assertSame('held', $this->line($advantage)['status'], 'Act 111 is not sent for Medicare Advantage');
        [$pid, $encounter] = [self::int($line['pid']), self::int($line['encounter'])];
        $this->assertTrue($this->ordererIsReferrer($covered));
        $starting = fn (string $start): array => array_values(array_filter(
            $this->claimSegments($pid, $encounter),
            static fn (string $s): bool => str_starts_with($s, $start)
        ));
        $this->assertSame([], $starting('REF*G1*'), 'not sent as a number');
        $this->assertCount(1, $starting('NM1*DK*'));

        // One an earlier version stored does not count as the encounter's number.
        $writer = new SiteWriter();
        $writer->addBillingOptions($pid, $encounter, null, 'ACT111');
        $this->assertFalse($writer->hasPriorAuthorization($pid, $encounter));
        QueryUtils::sqlStatementThrowException(
            "UPDATE `form_misc_billing_options` SET `prior_auth_number` = '123456789' WHERE `pid` = ? AND `encounter` = ?",
            [$pid, $encounter]
        );
        $this->assertTrue($writer->hasPriorAuthorization($pid, $encounter));
    }

    public function testASecondVisitThatDayGoesOnTheFirstVisitsEncounter(): void
    {
        $this->billElectronically();
        [$first, $second] = $this->stage([$this->row(), $this->otherVisitRow()]);

        $result = $this->post();

        $a = $this->line($first);
        $b = $this->line($second);
        $this->assertSame(['posted', 'posted'], [$a['status'], $b['status']]);
        $this->assertSame(self::text($a['encounter']), self::text($b['encounter']), 'one encounter, so one claim, for the day');
        $this->assertGreaterThanOrEqual(1, $result->visitsJoined);

        // The encounter is the first visit's: its number and its referring provider.
        $encounters = QueryUtils::fetchRecords(
            'SELECT e.`external_id`, u.`npi` FROM `form_encounter` AS e LEFT JOIN `users` AS u ON u.`id` = e.`referring_provider_id` WHERE e.`pid` = ?',
            [$a['pid']]
        );
        $this->assertSame([['GH-' . $this->token, $this->referringNpi]], array_map(self::text2(...), $encounters));

        // The second visit's referring provider is in the address book, and is read back
        // for its charge when the claim is generated.
        $entry = QueryUtils::querySingleRow('SELECT `lname`, `fname`, `abook_type` FROM `users` WHERE `npi` = ?', [$this->otherReferringNpi]);
        $this->assertSame(['Second', 'Sam', 'external_provider'], self::text2($entry));
        $referrers = new PostedLineReferrers();
        $own = $referrers->ofBillingLine(self::int($b['billing_id']));
        $this->assertNotNull($own);
        $this->assertSame(['Second', 'Sam', $this->otherReferringNpi], [$own->lastName, $own->firstName, $own->npi]);
        $this->assertNull($referrers->ofBillingLine(self::int($a['billing_id'])), 'the encounter\'s own visit follows the encounter');
        $this->assertNull($referrers->ofBillingLine(0), 'a charge that is not from a Gifford file');

        // One instance serves a whole batch: a line is read once, the 837 asks twice
        // (referring and ordering provider).
        QueryUtils::sqlStatementThrowException('UPDATE `gifford_charge_line` SET `billing_id` = NULL WHERE `billing_id` = ?', [self::int($b['billing_id'])]);
        $this->assertSame($this->otherReferringNpi, $referrers->ofBillingLine(self::int($b['billing_id']))?->npi, 'answered from the first look-up');
        $this->assertNull((new PostedLineReferrers())->ofBillingLine(self::int($b['billing_id'])), 'a new instance reads the table');
    }

    public function testAVisitThatDiffersInWhatAClaimCarriesOnceKeepsItsOwnEncounter(): void
    {
        $this->billElectronically();
        $differences = [
            'P' => ['chg_pos' => '22'],
            'M' => ['ins1_member_id' => '99999'],
            'A' => ['enc_auth_num' => 'AUTH' . $this->token],
            'C' => ['enc_accident_date' => '08/19/2026'],
        ];
        $pairs = [];
        foreach ($differences as $letter => $difference) {
            $patient = ['pat_mrn' => $this->mrn . $letter];
            $pairs[$letter] = $this->stage([
                $this->row($patient + ['encounter_num' => "GH-1$letter" . $this->token, 'chg_accession' => "A$letter" . $this->token]),
                $this->otherVisitRow($patient + $difference + ['encounter_num' => "GH-2$letter" . $this->token, 'chg_accession' => "B$letter" . $this->token]),
            ]);
        }
        // A referring provider the claim could not name: held on its own, as before.
        [, $unnamed] = $this->stage([
            $this->row(['pat_mrn' => $this->mrn . 'R', 'encounter_num' => 'GH-1R' . $this->token, 'chg_accession' => 'AR' . $this->token]),
            $this->otherVisitRow(['pat_mrn' => $this->mrn . 'R', 'encounter_num' => 'GH-2R' . $this->token, 'chg_accession' => 'BR' . $this->token, 'prov_ref_npi' => '']),
        ]);

        $this->post();

        foreach ($pairs as $letter => [$first, $second]) {
            $a = $this->line($first);
            $b = $this->line($second);
            $this->assertSame(['posted', 'posted'], [$a['status'], $b['status']], "case $letter");
            $this->assertNotSame(self::text($a['encounter']), self::text($b['encounter']), "case $letter");
        }
        $this->assertSame('held', $this->line($unnamed)['status']);
        $this->assertStringStartsWith('no referring provider:', $this->problems($unnamed)[0]);
    }

    public function testAVisitDoesNotJoinABilledEncounterButTheRestOfAJoinedVisitFollowsIt(): void
    {
        $this->billElectronically();
        [$first, $second] = $this->stage([$this->row(), $this->otherVisitRow()]);
        $this->post();
        $encounter = self::text($this->line($first)['encounter']);
        $this->assertSame($encounter, self::text($this->line($second)['encounter']));

        // The claim goes out. A third visit that day starts an encounter of its own; a
        // late charge of the second visit goes where the visit's charges are.
        QueryUtils::sqlStatementThrowException('UPDATE `billing` SET `billed` = 1 WHERE `encounter` = ?', [$encounter]);
        $third = 'V' . substr($this->token, 0, 4);
        $late = 'W' . substr($this->token, 0, 4);
        $this->price($third, '', '90.00');
        $this->price($late, '', '95.00');
        [$newVisit, $lateCharge] = $this->stage([
            $this->otherVisitRow(['encounter_num' => 'GH-3' . $this->token, 'chg_accession' => 'C' . $this->token, 'chg_cpt' => $third]),
            $this->otherVisitRow(['chg_accession' => 'D' . $this->token, 'chg_cpt' => $late]),
        ]);

        $this->post();

        $this->assertSame(['posted', 'posted'], [$this->line($newVisit)['status'], $this->line($lateCharge)['status']]);
        $this->assertNotSame($encounter, self::text($this->line($newVisit)['encounter']));
        $this->assertSame($encounter, self::text($this->line($lateCharge)['encounter']));
    }

    public function testVisitsOfAPaperPayerShareAnEncounterOnlyWithOneReferringProvider(): void
    {
        // The test's payer has no X12 partner: its claims go on paper, with room for one
        // referring provider.
        $same = ['pat_mrn' => $this->mrn . 'S', 'prov_ref_name' => 'Sender, Sue', 'prov_ref_npi' => $this->referringNpi];
        [$first, $second, $sameFirst, $sameSecond] = $this->stage([
            $this->row(),
            $this->otherVisitRow(),
            $this->row(['pat_mrn' => $this->mrn . 'S', 'encounter_num' => 'GH-1S' . $this->token, 'chg_accession' => 'AS' . $this->token]),
            $this->otherVisitRow($same + ['encounter_num' => 'GH-2S' . $this->token, 'chg_accession' => 'BS' . $this->token]),
        ]);

        $this->post();

        $this->assertSame(['posted', 'posted'], [$this->line($first)['status'], $this->line($second)['status']]);
        $this->assertNotSame(self::text($this->line($first)['encounter']), self::text($this->line($second)['encounter']));
        $this->assertSame(['posted', 'posted'], [$this->line($sameFirst)['status'], $this->line($sameSecond)['status']]);
        $this->assertSame(self::text($this->line($sameFirst)['encounter']), self::text($this->line($sameSecond)['encounter']));
    }

    public function testOnlyThePrimaryPayerDecidesWhetherVisitsWithTwoReferringProvidersShare(): void
    {
        $this->billElectronically();
        $paper = $this->paperPayer();
        // Primary electronic, secondary on paper: the 837P names each referring provider.
        $secondaryOnPaper = self::policy(2, $paper);
        // The other way round, another patient: the primary's paper claim has room for one.
        $primaryOnPaper = ['pat_mrn' => $this->mrn . 'P'] + self::policy(1, $paper) + self::policy(2, $this->payer);
        [$first, $second, $paperFirst, $paperSecond] = $this->stage([
            $this->row($secondaryOnPaper),
            $this->otherVisitRow($secondaryOnPaper),
            $this->row($primaryOnPaper + ['encounter_num' => 'GH-1P' . $this->token, 'chg_accession' => 'AP' . $this->token]),
            $this->otherVisitRow($primaryOnPaper + ['encounter_num' => 'GH-2P' . $this->token, 'chg_accession' => 'BP' . $this->token]),
        ]);

        $this->post();

        $this->assertSame(
            ['posted', 'posted', 'posted', 'posted'],
            array_map(fn (int $id): string => self::text($this->line($id)['status']), [$first, $second, $paperFirst, $paperSecond])
        );
        $this->assertSame(
            [['primary', (string) $this->companyId], ['secondary', (string) $this->paperCompanyId]],
            array_map(self::text2(...), QueryUtils::fetchRecords(
                "SELECT `type`, `provider` FROM `insurance_data` WHERE `pid` = ? AND `provider` NOT IN ('', '0') ORDER BY `type`",
                [$this->line($first)['pid']]
            )),
            'the paper payer is the secondary'
        );
        $this->assertSame(self::text($this->line($first)['encounter']), self::text($this->line($second)['encounter']));
        $this->assertNotSame(self::text($this->line($paperFirst)['encounter']), self::text($this->line($paperSecond)['encounter']));
    }

    public function testMedicareBehindAnotherPayerGetsItsSecondaryMedicareTypeFromThePrimary(): void
    {
        $medicare = $this->paperPayer();
        QueryUtils::sqlStatementThrowException('UPDATE `insurance_companies` SET `ins_type_code` = 2 WHERE `id` = ?', [$this->paperCompanyId]);
        $medicareType = static fn (int $lineId, self $test): string => self::text(QueryUtils::fetchSingleValue(
            "SELECT `policy_type` FROM `insurance_data` WHERE `pid` = ? AND `type` = 'secondary'",
            'policy_type',
            [$test->line($lineId)['pid']]
        ));

        // A commercial primary: working aged.
        [$commercial] = $this->stage([$this->row(self::policy(1, $this->payer) + self::policy(2, $medicare))]);
        $this->post();
        $this->assertSame('posted', self::text($this->line($commercial)['status']));
        $this->assertSame('12', $medicareType($commercial, $this), 'Medicare behind a commercial plan');
        $this->assertSame(
            '',
            self::text(QueryUtils::fetchSingleValue(
                "SELECT COALESCE(`policy_type`, '') AS t FROM `insurance_data` WHERE `pid` = ? AND `type` = 'primary'",
                't',
                [$this->line($commercial)['pid']]
            )),
            'the primary gets no type'
        );

        // Tricare primary, another patient: other federal agency.
        QueryUtils::sqlStatementThrowException('UPDATE `insurance_companies` SET `ins_type_code` = 5 WHERE `id` = ?', [$this->companyId]);
        [$tricare] = $this->stage([
            $this->row(['pat_mrn' => $this->mrn . 'T', 'encounter_num' => 'GH-T' . $this->token, 'chg_accession' => 'AT' . $this->token]
                + self::policy(1, $this->payer) + self::policy(2, $medicare)),
        ]);
        $this->post();
        $this->assertSame('posted', self::text($this->line($tricare)['status']));
        $this->assertSame('16', $medicareType($tricare, $this), 'Medicare behind Tricare');

        // A type a person chose stays when a later visit posts.
        QueryUtils::sqlStatementThrowException(
            "UPDATE `insurance_data` SET `policy_type` = '43' WHERE `pid` = ? AND `type` = 'secondary'",
            [$this->line($tricare)['pid']]
        );
        [$later] = $this->stage([
            $this->row(['pat_mrn' => $this->mrn . 'T', 'encounter_num' => 'GH-T2' . $this->token, 'chg_accession' => 'BT' . $this->token,
                'enc_admit_date' => '08/21/2026', 'chg_dos' => '08/21/2026']
                + self::policy(1, $this->payer) + self::policy(2, $medicare)),
        ]);
        $this->post();
        $this->assertSame('posted', self::text($this->line($later)['status']));
        $this->assertSame('43', $medicareType($later, $this), "a person's choice stays");
        QueryUtils::sqlStatementThrowException('UPDATE `insurance_companies` SET `ins_type_code` = 17 WHERE `id` = ?', [$this->companyId]);
    }

    public function testAVaCommunityCareVisitWithNoAuthorizationNumberIsBilledToTheOtherPayer(): void
    {
        QueryUtils::sqlStatementThrowException('UPDATE `insurance_companies` SET `cms_id` = ? WHERE `id` = ?', [VaCommunityCare::PAYER_ID, $this->companyId]);
        $primary = fn (int $lineId): string => self::text(QueryUtils::fetchSingleValue(
            "SELECT `provider` FROM `insurance_data` WHERE `pid` = ? AND `type` = 'primary' ORDER BY `date` DESC, `id` DESC LIMIT 1",
            'provider',
            [$this->line($lineId)['pid']]
        ));

        // No insurance company has the other payer's ID yet: the visit waits for one.
        [$unauthorized] = $this->stage([$this->row()]);
        $this->post();
        $this->assertSame('held', $this->line($unauthorized)['status']);
        $this->assertSame([VaCommunityCare::problem($this->payer, 'TEST PAYER')], $this->problems($unauthorized));

        // With one, it posts there; a visit with a number goes to VA Community Care.
        $other = $this->otherPayer(VaCommunityCare::UNAUTHORIZED_PAYER_ID);
        [$authorized] = $this->stage([$this->row([
            'pat_mrn' => $this->mrn . 'A',
            'encounter_num' => 'GH-A' . $this->token,
            'chg_accession' => 'AA' . $this->token,
            'enc_auth_num' => 'VA0012345',
        ])]);
        $this->post();

        $this->assertSame(['posted', 'posted'], [$this->line($unauthorized)['status'], $this->line($authorized)['status']]);
        $this->assertSame((string) $other, $primary($unauthorized));
        $this->assertSame((string) $this->companyId, $primary($authorized));
        $this->assertSame(
            '38097',
            self::text(QueryUtils::fetchSingleValue(
                "SELECT `policy_number` FROM `insurance_data` WHERE `pid` = ? AND `type` = 'primary' AND `provider` = ?",
                'policy_number',
                [$this->line($unauthorized)['pid'], $other]
            )),
            'the policy keeps the member id the file gives'
        );

        // A person gets the number, puts it on the encounter and the policy back; the visit's
        // late charge leaves both as they are.
        $line = $this->line($unauthorized);
        (new SiteWriter())->addBillingOptions(self::int($line['pid']), self::int($line['encounter']), null, 'VA0099999');
        QueryUtils::sqlStatementThrowException(
            "UPDATE `insurance_data` SET `provider` = ? WHERE `pid` = ? AND `type` = 'primary'",
            [$this->companyId, $line['pid']]
        );
        [$late] = $this->stage([$this->row(['chg_accession' => 'L' . $this->token, 'chg_cpt' => $this->bareCode])]);
        $this->post();

        $this->assertSame('posted', $this->line($late)['status']);
        $this->assertSame($line['encounter'], $this->line($late)['encounter']);
        $this->assertSame((string) $this->companyId, $primary($late));
    }

    public function testAMedicarePatientsSecondExamOfAKindPaidOncePerPatientWaitsForAPerson(): void
    {
        QueryUtils::sqlStatementThrowException('UPDATE `insurance_companies` SET `ins_type_code` = 2 WHERE `id` = ?', [$this->companyId]);
        $lists = new ExamLists();
        [$examId] = $lists->addExam('Once ' . $this->token, $this->bareCode, 7, new \DateTimeImmutable(self::NOW));
        $this->assertIsInt($examId);
        $this->assertSame([], $lists->setRules($examId, '', '', true, false, 7, new \DateTimeImmutable(self::NOW)));
        $otherDay = static fn (string $visit, string $day, string $accession): array => [
            'encounter_num' => $visit, 'chg_dos' => $day, 'enc_admit_date' => $day, 'chg_accession' => $accession,
        ];

        [$first] = $this->stage([$this->row(['chg_cpt' => $this->bareCode, 'chg_accession' => 'F' . $this->token])]);
        $this->assertSame(1, $this->post()->posted, 'the first one posts');

        [$second] = $this->stage([$this->row(['chg_cpt' => $this->bareCode] + $otherDay('GH-9' . $this->token, '08/27/2026', 'S' . $this->token))]);
        $this->assertSame(0, $this->post()->posted);
        $this->assertSame('held', $this->line($second)['status']);
        $this->assertSame(
            ['once per patient: Medicare pays one ' . $this->bareCode . ' (Once ' . $this->token . ') per patient, and this patient has '
                . $this->bareCode . ' on 2026-08-20; post it anyway, or skip it'],
            $this->problems($second)
        );
        $review = new ReviewRepository(new ChargeRowParser(), new PayerMap());
        $held = array_values(array_filter($review->heldLines(), static fn (HeldLine $l): bool => $l->id === $second));
        $this->assertTrue($held[0]->lifetime, 'the review page offers Post it');

        $this->assertTrue($review->release($second, new \DateTimeImmutable(self::NOW)));
        $this->assertSame(1, $this->post()->posted);
        $this->assertSame('posted', $this->line($first)['status']);

        // Not Medicare: nobody is asked.
        QueryUtils::sqlStatementThrowException('UPDATE `insurance_companies` SET `ins_type_code` = 17 WHERE `id` = ?', [$this->companyId]);
        [$third] = $this->stage([$this->row(['chg_cpt' => $this->bareCode] + $otherDay('GH-8' . $this->token, '08/29/2026', 'T' . $this->token))]);
        $this->assertSame(1, $this->post()->posted);
        $this->assertSame('posted', $this->line($third)['status']);
    }

    public function testAMedicareSupplementSentAsPrimaryWaitsThenPostsWithMedicareFirst(): void
    {
        $medicare = $this->paperPayer();
        QueryUtils::sqlStatementThrowException('UPDATE `insurance_companies` SET `ins_type_code` = 2 WHERE `id` = ?', [$this->paperCompanyId]);
        $supplement = ['ins1_member_id' => 'ZIBV' . $this->token];
        [$line] = $this->stage([$this->row($supplement + self::policy(2, $medicare))]);

        $this->assertSame(0, $this->post()->posted);
        $this->assertSame('held', self::text($this->line($line)['status']));
        $this->assertSame(
            ['supplement first: ' . $this->payer . ' member ZIBV' . $this->token . ' (TEST PAYER) is a Medicare supplement sent as the primary,'
                . ' with Medicare (' . $medicare . ') as payer 2; post it anyway to post it with Medicare first, or skip it'],
            $this->problems($line)
        );
        $review = new ReviewRepository(new ChargeRowParser(), new PayerMap());
        $held = array_values(array_filter($review->heldLines(), static fn (HeldLine $l): bool => $l->id === $line));
        $this->assertTrue($held[0]->supplementFirst, 'the review page offers Post it');

        $this->assertTrue($review->release($line, new \DateTimeImmutable(self::NOW)));
        $this->assertSame(1, $this->post()->posted);
        $this->assertSame(
            [['primary', (string) $this->paperCompanyId, '38092'], ['secondary', (string) $this->companyId, 'ZIBV' . $this->token]],
            array_map(static fn (array $r): array => array_values(array_map(self::text(...), $r)), QueryUtils::fetchRecords(
                "SELECT `type`, `provider`, `policy_number` FROM `insurance_data` WHERE `pid` = ? AND `provider` NOT IN ('', '0') ORDER BY `type`",
                [$this->line($line)['pid']]
            )),
            'Medicare first, the supplement second'
        );
    }

    public function testTheClaimNamesAJoinedVisitsProvidersOnItsOwnLines(): void
    {
        $this->billElectronically();
        // The second visit is read by another radiologist as well as referred by another provider.
        QueryUtils::sqlInsert(
            "INSERT INTO `users` (`username`, `password`, `authorized`, `active`, `fname`, `lname`, `npi`, `facility_id`)"
            . " VALUES (?, '', 1, 1, 'Olga', 'Other', ?, ?)",
            ['other' . strtolower($this->token), $this->otherRenderingNpi, $this->facilityId]
        );
        [$first, $second] = $this->stage([
            $this->row(),
            $this->otherVisitRow(['prov_rend_name' => 'Other, Olga', 'prov_rend_npi' => $this->otherRenderingNpi]),
        ]);
        $this->post();
        $line = $this->line($first);
        $pid = self::int($line['pid']);
        $encounter = self::int($line['encounter']);
        $this->assertSame($encounter, self::int($this->line($second)['encounter']), 'another reader does not keep the visits apart');

        $own = 'NM1*DN*1*SECOND*SAM****XX*' . $this->otherReferringNpi;
        $claim = $this->claimSegments($pid, $encounter);
        $header = array_slice($claim, 0, self::firstIndex($claim, 'LX*'));
        $this->assertContains('NM1*DN*1*SENDER*SUE****XX*' . $this->referringNpi, $header, 'the claim names the encounter\'s referring provider');
        $this->assertNotContains($own, $header);
        $this->assertNotContains($own, $this->serviceLine($claim, $this->code), 'the first visit\'s charge has the claim\'s');
        $this->assertContains($own, $this->serviceLine($claim, $this->bareCode));
        $this->assertSame([], array_filter($claim, static fn (string $segment): bool => str_starts_with($segment, 'NM1*DK*')), 'no ordering provider on the encounter');

        // Each charge keeps its own rendering provider (billing.provider_id): the one who
        // is not the encounter's is named on the line (loop 2420A).
        $this->assertSame(['NM1*82*1*OTHER*OLGA****XX*' . $this->otherRenderingNpi], self::renderingProviders($this->serviceLine($claim, $this->bareCode)));
        $this->assertSame([], self::renderingProviders($this->serviceLine($claim, $this->code)));

        // Act 111: the encounter's referring provider is its ordering provider too. Each
        // charge then names the provider who ordered it.
        (new SiteWriter())->orderingProviderFromReferrer($pid, $encounter);
        $claim = $this->claimSegments($pid, $encounter);
        $this->assertContains('NM1*DK*1*SENDER*SUE****XX*' . $this->referringNpi, $this->serviceLine($claim, $this->code));
        $this->assertContains('NM1*DK*1*SECOND*SAM****XX*' . $this->otherReferringNpi, $this->serviceLine($claim, $this->bareCode));
        $this->assertNotContains('NM1*DK*1*SENDER*SUE****XX*' . $this->referringNpi, $this->serviceLine($claim, $this->bareCode));
    }

    public function testTheEncountersOwnVisitFollowsTheReferringProviderAPersonCorrected(): void
    {
        $this->billElectronically();
        [$first] = $this->stage([$this->row(), $this->otherVisitRow()]);
        $this->post();
        $line = $this->line($first);
        $pid = self::int($line['pid']);
        $encounter = self::int($line['encounter']);

        // Gifford named the wrong referring provider and a biller puts the right one on the encounter.
        $corrected = QueryUtils::sqlInsert(
            "INSERT INTO `users` (`username`, `password`, `authorized`, `active`, `fname`, `lname`, `npi`, `abook_type`)"
            . " VALUES ('', '', 0, 1, 'Cora', 'Corrected', ?, 'external_provider')",
            [$this->otherRenderingNpi]
        );
        QueryUtils::sqlStatementThrowException(
            'UPDATE `form_encounter` SET `referring_provider_id` = ? WHERE `pid` = ? AND `encounter` = ?',
            [$corrected, $pid, $encounter]
        );

        $claim = $this->claimSegments($pid, $encounter);
        $header = array_slice($claim, 0, self::firstIndex($claim, 'LX*'));
        $this->assertContains('NM1*DN*1*CORRECTED*CORA****XX*' . $this->otherRenderingNpi, $header);
        $this->assertSame([], self::referringProviders($this->serviceLine($claim, $this->code)), 'the file\'s is not sent for the encounter\'s own visit');
        $this->assertSame(['NM1*DN*1*SECOND*SAM****XX*' . $this->otherReferringNpi], self::referringProviders($this->serviceLine($claim, $this->bareCode)));
    }

    public function testVisitsPostedToEncountersOfTheirOwnMergeWhileNeitherIsBilled(): void
    {
        $this->billElectronically();
        [$first, $second] = $this->splitDay('', ['enc_dx_codes' => 'I50.20,J18.9']);
        $pid = self::int($this->line($first)['pid']);
        $kept = self::int($this->line($first)['encounter']);
        $emptied = self::int($this->line($second)['encounter']);
        // Act 111 named the second visit's ordering provider on its claim.
        (new SiteWriter())->orderingProviderFromReferrer($pid, $emptied);
        $merger = new SameDayMerger();

        $dry = $merger->run(false, $pid);
        $this->assertCount(1, $dry);
        $this->assertSame([$emptied, $kept, null, []], [$dry[0]->encounter, $dry[0]->into, $dry[0]->skipped, $dry[0]->saved]);
        $this->assertSame($emptied, self::int($this->line($second)['encounter']), 'a dry run writes nothing');

        /** @var list<array<string, mixed>> $saved */
        $saved = [];
        $done = $merger->run(true, $pid, static function (SameDayMerge $merge) use (&$saved): void {
            $saved[] = $merge->saved;
        });
        $this->assertCount(1, $done);
        $this->assertSame([$emptied, $kept, null], [$done[0]->encounter, $done[0]->into, $done[0]->skipped]);

        // The charges are on the first visit's encounter, with the diagnosis it lacked.
        $this->assertSame($kept, self::int($this->line($second)['encounter']));
        $active = QueryUtils::fetchRecords(
            'SELECT `code_type`, `code` FROM `billing` WHERE `pid` = ? AND `encounter` = ? AND `activity` = 1 ORDER BY `id`',
            [$pid, $kept]
        );
        $this->assertSame(
            [['ICD10', 'I50.20'], ['ICD10', 'Z95.811'], ['CPT4', $this->code], ['ICD10', 'J18.9'], ['CPT4', $this->bareCode]],
            array_map(self::text2(...), $active)
        );
        $this->assertTrue($this->ordererIsReferrer($first), 'the lines still name who ordered them');

        // The emptied encounter is gone, and what it was is saved; the diagnosis both had stays behind, off.
        foreach (['form_encounter', 'forms'] as $table) {
            $this->assertSame([], QueryUtils::fetchRecords('SELECT 1 FROM `' . $table . '` WHERE `pid` = ? AND `encounter` = ?', [$pid, $emptied]), $table);
        }
        $behind = QueryUtils::fetchRecords('SELECT `code`, `activity` FROM `billing` WHERE `pid` = ? AND `encounter` = ?', [$pid, $emptied]);
        $this->assertSame([['I50.20', '0']], array_map(self::text2(...), $behind));
        $this->assertCount(1, $saved);
        $this->assertStringContainsString('"external_id":"GH-2' . $this->token . '"', json_encode($saved, JSON_THROW_ON_ERROR));

        // The claim names the second visit's referring provider on its own charge.
        $referrers = new PostedLineReferrers();
        $this->assertSame($this->otherReferringNpi, $referrers->ofBillingLine(self::int($this->line($second)['billing_id']))?->npi);
        $this->assertNull($referrers->ofBillingLine(self::int($this->line($first)['billing_id'])));
        $this->assertSame([], $merger->run(true, $pid), 'nothing is left to merge');

        // A late charge of the merged visit goes where the visit's charges are.
        $lateCode = 'W' . substr($this->token, 0, 4);
        $this->price($lateCode, '', '95.00');
        [$late] = $this->stage([$this->otherVisitRow(['encounter_num' => 'GH-2' . $this->token, 'chg_accession' => 'D' . $this->token, 'chg_cpt' => $lateCode])]);
        $this->post();
        $this->assertSame(['posted', $kept], [$this->line($late)['status'], self::int($this->line($late)['encounter'])]);
    }

    public function testAMergeLeavesAnEncounterThatIsBilledOrThatAPersonWorkedOn(): void
    {
        $this->billElectronically();
        $cases = [
            'B' => [MergeSkip::Billed, []],
            'T' => [MergeSkip::OtherBilled, []],
            'C' => [MergeSkip::ClaimHistory, []],
            'N' => [MergeSkip::Worked, []],
            'F' => [MergeSkip::OtherForms, []],
            'A' => [MergeSkip::DiffersOnClaim, ['enc_auth_num' => 'AUTH' . $this->token]],
            'R' => [MergeSkip::ReferrerChanged, []],
            'O' => [MergeSkip::BillingOptions, []],
        ];
        $merger = new SameDayMerger();
        foreach ($cases as $letter => [$expected, $overrides]) {
            [$first, $second] = $this->splitDay($letter, $overrides);
            $pid = self::int($this->line($first)['pid']);
            $kept = self::int($this->line($first)['encounter']);
            $own = self::int($this->line($second)['encounter']);
            if ($letter === 'O') {
                // A person typed an authorization number on the second visit's encounter.
                (new SiteWriter())->addBillingOptions($pid, $own, null, 'TYPED' . $this->token);
            }
            $statement = match ($letter) {
                'B' => ['UPDATE `billing` SET `billed` = 1 WHERE `pid` = ? AND `encounter` = ?', [$pid, $own]],
                'T' => ['UPDATE `billing` SET `billed` = 1 WHERE `pid` = ? AND `encounter` = ?', [$pid, $kept]],
                'C' => [
                    'INSERT INTO `claims` (`patient_id`, `encounter_id`, `version`, `payer_id`, `status`, `payer_type`, `bill_time`, `submitted_claim`)'
                    . " VALUES (?, ?, 1, 0, 1, 0, NOW(), '')",
                    [$pid, $own],
                ],
                'N' => ["UPDATE `form_encounter` SET `billing_note` = 'called the payer' WHERE `pid` = ? AND `encounter` = ?", [$pid, $own]],
                'F' => [
                    'INSERT INTO `forms` (`date`, `encounter`, `form_name`, `form_id`, `pid`, `user`, `groupname`, `authorized`, `formdir`)'
                    . " VALUES (NOW(), ?, 'SOAP', 0, ?, 'admin', 'Default', 1, 'soap')",
                    [$own, $pid],
                ],
                'R' => ['UPDATE `form_encounter` SET `referring_provider_id` = ? WHERE `pid` = ? AND `encounter` = ?', [$this->providerId, $pid, $own]],
                default => null,
            };
            if ($statement !== null) {
                QueryUtils::sqlStatementThrowException($statement[0], $statement[1]);
            }

            $outcomes = $merger->run(true, $pid);

            $this->assertCount(1, $outcomes, "case $letter");
            $this->assertSame([$own, null, $expected], [$outcomes[0]->encounter, $outcomes[0]->into, $outcomes[0]->skipped], "case $letter");
            $this->assertSame($own, self::int($this->line($second)['encounter']), "case $letter");
            $this->assertCount(2, QueryUtils::fetchRecords('SELECT 1 FROM `form_encounter` WHERE `pid` = ?', [$pid]), "case $letter");
        }
    }

    public function testAMergeOfAPaperPayersVisitsNeedsOneReferringProvider(): void
    {
        // The test's payer has no X12 partner: one referring provider box on its claim.
        [$first, $second] = $this->splitDay();
        [$sameFirst, $sameSecond] = $this->splitDay('S', ['prov_ref_name' => 'Sender, Sue', 'prov_ref_npi' => $this->referringNpi]);
        $merger = new SameDayMerger();

        $outcomes = $merger->run(true, self::int($this->line($first)['pid']));
        $this->assertSame([MergeSkip::PaperReferrers], array_map(static fn (SameDayMerge $merge): ?MergeSkip => $merge->skipped, $outcomes));
        $this->assertNotSame(self::int($this->line($first)['encounter']), self::int($this->line($second)['encounter']));

        $outcomes = $merger->run(true, self::int($this->line($sameFirst)['pid']));
        $this->assertSame([null], array_map(static fn (SameDayMerge $merge): ?MergeSkip => $merge->skipped, $outcomes));
        $this->assertSame(self::int($this->line($sameFirst)['encounter']), self::int($this->line($sameSecond)['encounter']));
    }

    public function testAMergeAsksOnlyThePrimaryPayerWhetherTheClaimIsOnPaper(): void
    {
        $this->billElectronically();
        $paper = $this->paperPayer();
        [$first, $second] = $this->splitDay('', [], self::policy(2, $paper));
        [$paperFirst, $paperSecond] = $this->splitDay('P', [], self::policy(1, $paper) + self::policy(2, $this->payer));
        $merger = new SameDayMerger();

        $outcomes = $merger->run(true, self::int($this->line($first)['pid']));
        $this->assertSame([null], array_map(static fn (SameDayMerge $merge): ?MergeSkip => $merge->skipped, $outcomes));
        $this->assertSame(self::int($this->line($first)['encounter']), self::int($this->line($second)['encounter']));

        $outcomes = $merger->run(true, self::int($this->line($paperFirst)['pid']));
        $this->assertSame([MergeSkip::PaperReferrers], array_map(static fn (SameDayMerge $merge): ?MergeSkip => $merge->skipped, $outcomes));
        $this->assertNotSame(self::int($this->line($paperFirst)['encounter']), self::int($this->line($paperSecond)['encounter']));
    }

    /**
     * A second insurance company with no X12 partner (its claims go on paper), mapped to
     * the mnemonic returned.
     */
    private function paperPayer(): string
    {
        $mnemonic = 'PPR' . $this->token;
        $this->paperCompanyId = QueryUtils::generateId();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `ins_type_code`) VALUES (?, ?, '', 17)",
            [$this->paperCompanyId, 'Paper ' . $this->token]
        );
        $this->giveAddress($this->paperCompanyId);
        (new PayerMap())->set($mnemonic, $this->paperCompanyId, new \DateTimeImmutable(self::NOW));

        return $mnemonic;
    }

    /**
     * A second insurance company with that payer ID.
     */
    private function otherPayer(string $payerId): int
    {
        $this->paperCompanyId = QueryUtils::generateId();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `ins_type_code`) VALUES (?, ?, ?, 17)",
            [$this->paperCompanyId, 'Other ' . $this->token, $payerId]
        );
        $this->giveAddress($this->paperCompanyId);

        return $this->paperCompanyId;
    }

    /**
     * The file's columns of the policy with that rank, for the test's patient.
     *
     * @return array<string, string>
     */
    private static function policy(int $rank, string $mnemonic): array
    {
        return [
            "ins{$rank}_rank" => (string) $rank,
            "ins{$rank}_mnemonic" => $mnemonic,
            "ins{$rank}_payer_name" => 'PAYER ' . $rank,
            "ins{$rank}_member_id" => '3809' . $rank,
            "ins{$rank}_sub_name" => 'Testpatient, Ann',
            "ins{$rank}_sub_dob" => '03/25/1964',
            "ins{$rank}_sub_gender" => 'F',
            "ins{$rank}_relate" => '18',
        ];
    }

    /**
     * Two visits of a patient's day on encounters of their own, as the import posted them
     * before it put a day's visits on one.
     *
     * @param array<string, string> $second what the second visit's row has otherwise
     * @param array<string, string> $both what both visits' rows have otherwise
     * @return array{int, int} the two lines' ids
     */
    private function splitDay(string $suffix = '', array $second = [], array $both = []): array
    {
        $patient = $both + ($suffix === '' ? [] : ['pat_mrn' => $this->mrn . $suffix]);
        [$a] = $this->stage([$this->row($patient + ['encounter_num' => "GH-1$suffix" . $this->token, 'chg_accession' => "A$suffix" . $this->token])]);
        $this->post();
        $first = $this->line($a);
        // A billed encounter takes no other visit.
        QueryUtils::sqlStatementThrowException('UPDATE `billing` SET `billed` = 1 WHERE `pid` = ? AND `encounter` = ?', [$first['pid'], $first['encounter']]);
        [$b] = $this->stage([$this->otherVisitRow($patient + $second + ['encounter_num' => "GH-2$suffix" . $this->token, 'chg_accession' => "B$suffix" . $this->token])]);
        $this->post();
        QueryUtils::sqlStatementThrowException('UPDATE `billing` SET `billed` = 0 WHERE `pid` = ? AND `encounter` = ?', [$first['pid'], $first['encounter']]);
        $this->assertSame(['posted', 'posted'], [$first['status'], $this->line($b)['status']]);
        $this->assertNotSame(self::int($first['encounter']), self::int($this->line($b)['encounter']));

        return [$a, $b];
    }

    /**
     * The 837P for the encounter, generated with the Gifford claim rules, as segments.
     *
     * @return list<string>
     */
    private function claimSegments(int $pid, int $encounter): array
    {
        // The claim reads the billing facility's tax id.
        QueryUtils::sqlStatementThrowException("UPDATE `facility` SET `federal_ein` = '03-0000000' WHERE `id` = ?", [$this->facilityId]);
        $facilityId = $this->facilityId;
        $listener = static function (Claim837PRulesEvent $event) use ($facilityId): void {
            $event->setRules(new GiffordClaimRules($event->getRules(), $facilityId, new PostedLineReferrers()));
        };
        $dispatcher = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
        $dispatcher->addListener(Claim837PRulesEvent::EVENT_NAME, $listener, -1000);
        try {
            $log = '';
            $x12 = X125010837P::genX12837P($pid, $encounter, $this->partnerId, $log);
        } finally {
            $dispatcher->removeListener(Claim837PRulesEvent::EVENT_NAME, $listener);
        }
        $this->assertIsString($x12);

        return array_values(array_filter(array_map(trim(...), explode('~', $x12)), static fn (string $segment): bool => $segment !== ''));
    }

    /**
     * Give the test's payer an X12 partner: its claims go out electronically.
     */
    private function billElectronically(): void
    {
        $this->partnerId = QueryUtils::generateId();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `x12_partners` (`id`, `name`, `id_number`, `x12_sender_id`, `x12_receiver_id`, `processing_format`)"
            . " VALUES (?, ?, '123456789', 'SENDER', 'RECEIVER', 'standard')",
            [$this->partnerId, 'Partner ' . $this->token]
        );
        QueryUtils::sqlStatementThrowException(
            'UPDATE `insurance_companies` SET `x12_default_partner_id` = ? WHERE `id` = ?',
            [$this->partnerId, $this->companyId]
        );
    }

    /**
     * The segments of the service line (loop 2400) billing this code.
     *
     * @param list<string> $claim
     * @return list<string>
     */
    private function serviceLine(array $claim, string $code): array
    {
        $line = [];
        $found = false;
        foreach ($claim as $segment) {
            if (str_starts_with($segment, 'LX*') || str_starts_with($segment, 'SE*')) {
                if ($found) {
                    return $line;
                }
                $line = [];
            }
            $line[] = $segment;
            $found = $found || str_starts_with($segment, 'SV1*HC:' . $code);
        }
        $this->fail("no service line for $code");
    }

    /**
     * @param list<string> $segments
     * @return list<string> the rendering provider segments among them
     */
    private static function renderingProviders(array $segments): array
    {
        return array_values(array_filter($segments, static fn (string $segment): bool => str_starts_with($segment, 'NM1*82*')));
    }

    /**
     * @param list<string> $segments
     * @return list<string> the referring provider segments among them
     */
    private static function referringProviders(array $segments): array
    {
        return array_values(array_filter($segments, static fn (string $segment): bool => str_starts_with($segment, 'NM1*DN*')));
    }

    /**
     * @param list<string> $claim
     */
    private static function firstIndex(array $claim, string $prefix): int
    {
        foreach ($claim as $i => $segment) {
            if (str_starts_with($segment, $prefix)) {
                return $i;
            }
        }

        return count($claim);
    }

    /**
     * Another visit of the same patient the same day: another exam, referred by another provider.
     *
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function otherVisitRow(array $overrides = []): array
    {
        return $this->row($overrides + [
            'encounter_num' => 'GH-2' . $this->token,
            'chg_accession' => 'B' . $this->token,
            'chg_cpt' => $this->bareCode,
            'chg_location' => 'GHC.OTHER',
            'prov_ref_name' => 'Second, Sam',
            'prov_ref_npi' => $this->otherReferringNpi,
        ]);
    }

    /**
     * Whether the posted line's encounter has its referring provider as ordering provider too.
     */
    private function ordererIsReferrer(int $lineId): bool
    {
        $line = $this->line($lineId);
        $row = QueryUtils::querySingleRow(
            'SELECT `referring_provider_id`, `ordering_provider_id` FROM `form_encounter` WHERE `pid` = ? AND `encounter` = ?',
            [$line['pid'], $line['encounter']]
        );
        $this->assertIsArray($row);
        $referrer = self::text($row['referring_provider_id']);
        $this->assertNotContains($referrer, ['', '0'], 'the file names a referring provider');

        return self::text($row['ordering_provider_id']) === $referrer;
    }

    public function testAVisitIsHeldWhileAPayersInsuranceCompanyHasNoAddress(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `addresses` WHERE `foreign_id` = ?', [$this->companyId]);
        [$lineId] = $this->stage([$this->row()]);

        $this->post();

        $this->assertSame('held', $this->line($lineId)['status']);
        $this->assertSame(
            [sprintf(
                'no payer address: payer %s (TEST PAYER): insurance company %d has no address; it posts once the address is added under Admin > Practice > Insurance Companies',
                $this->payer,
                $this->companyId
            )],
            $this->problems($lineId)
        );

        // A row with only a city is no address either; the full one lets the line post by itself.
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `addresses` (`id`, `line1`, `city`, `state`, `zip`, `foreign_id`) VALUES (?, '', 'Randolph', '', '', ?)",
            [QueryUtils::generateId(), $this->companyId]
        );
        $this->post();
        $this->assertSame('held', $this->line($lineId)['status']);
        $this->giveAddress($this->companyId);
        $this->post();
        $this->assertSame('posted', $this->line($lineId)['status']);
    }

    public function testAGenericPayerHoldsTheVisitUntilAPersonChoosesThePatientsInsurance(): void
    {
        $generic = [
            'ins2_rank' => '2',
            'ins2_mnemonic' => 'GENCOMM',
            'ins2_payer_name' => 'GENERIC COMMERCIAL',
            'ins2_member_id' => 'G-' . $this->token,
            'ins2_sub_name' => 'Testpatient, Ann',
            'ins2_sub_dob' => '03/25/1964',
            'ins2_sub_gender' => 'F',
            'ins2_relate' => '18',
        ];
        [$lineId] = $this->stage([$this->row($generic)]);

        $this->post();

        $this->assertSame('held', $this->line($lineId)['status']);
        $this->assertSame(
            ["generic payer: GENCOMM (GENERIC COMMERCIAL) does not say who the payer is; choose the patient's insurance company for it on Fees > Gifford Charges, or skip the line"],
            $this->problems($lineId)
        );
        $review = new ReviewRepository(new ChargeRowParser(), new PayerMap());
        $held = array_values(array_filter($review->heldLines(), static fn (HeldLine $l): bool => $l->id === $lineId));
        $this->assertSame([['rank' => 2, 'mnemonic' => 'GENCOMM', 'name' => 'GENERIC COMMERCIAL']], $held[0]->genericPayers);

        // Releasing the line does not let it through: only a choice does.
        $now = new \DateTimeImmutable(self::NOW);
        $this->assertTrue($review->release($lineId, $now));
        $this->post();
        $this->assertSame('held', $this->line($lineId)['status']);

        $this->assertSame(['that line has no generic payer in that place'], $review->choosePayer($lineId, 1, $this->companyId, 7, $now));
        $this->assertSame(['choose an insurance company from the list'], $review->choosePayer($lineId, 2, 0, 7, $now));
        $this->assertSame([], $review->choosePayer($lineId, 2, $this->companyId, 7, $now));
        $held = array_values(array_filter($review->heldLines(), static fn (HeldLine $l): bool => $l->id === $lineId));
        $this->assertSame([], $held[0]->genericPayers, 'nothing left to choose');
        $this->post();

        $line = $this->line($lineId);
        $this->assertSame('posted', $line['status']);
        $this->assertSame(
            [['primary', (string) $this->companyId, '38097'], ['secondary', (string) $this->companyId, 'G-' . $this->token]],
            array_map(self::text2(...), QueryUtils::fetchRecords(
                "SELECT `type`, `provider`, `policy_number` FROM `insurance_data` WHERE `pid` = ? AND `provider` NOT IN ('', '0') ORDER BY `type`",
                [$line['pid']]
            )),
            'the policy is on the chart under the company chosen'
        );

        // The patient's next visit with that policy posts by itself.
        [$later] = $this->stage([$this->row($generic + [
            'encounter_num' => 'GN-' . $this->token,
            'enc_admit_date' => '08/21/2026',
            'chg_dos' => '08/21/2026',
            'chg_accession' => 'N' . $this->token,
        ])]);
        $this->post();
        $this->assertSame('posted', $this->line($later)['status']);
        $this->assertSame(['that line is no longer held'], $review->choosePayer($later, 2, $this->companyId, 7, $now));
    }

    public function testTheGenericCommercialPayerBehindMedicarePostsAndStaysOffTheClaim(): void
    {
        $this->billElectronically();
        QueryUtils::sqlStatementThrowException('UPDATE `insurance_companies` SET `ins_type_code` = 2 WHERE `id` = ?', [$this->companyId]);
        // GENCOMM's company, as on 2400: no address.
        $this->paperCompanyId = QueryUtils::generateId();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `ins_type_code`) VALUES (?, ?, '', 17)",
            [$this->paperCompanyId, 'Generic ' . $this->token]
        );
        $payers = new PayerMap();
        $before = $payers->insuranceCompanyId('GENCOMM');
        $payers->set('GENCOMM', $this->paperCompanyId, new \DateTimeImmutable(self::NOW));
        try {
            [$lineId] = $this->stage([$this->row([
                'ins2_rank' => '2',
                'ins2_mnemonic' => 'GENCOMM',
                'ins2_payer_name' => 'GENERIC COMMERCIAL',
                'ins2_member_id' => 'G-' . $this->token,
                'ins2_sub_name' => 'Testpatient, Ann',
                'ins2_sub_dob' => '03/25/1964',
                'ins2_sub_gender' => 'F',
                'ins2_relate' => '18',
            ])]);

            $this->post();

            $line = $this->line($lineId);
            $this->assertSame('posted', $line['status'], 'no generic payer hold and no address hold');
            $this->assertSame(
                [['primary', (string) $this->companyId], ['secondary', (string) $this->paperCompanyId]],
                array_map(self::text2(...), QueryUtils::fetchRecords(
                    "SELECT `type`, `provider` FROM `insurance_data` WHERE `pid` = ? AND `provider` NOT IN ('', '0') ORDER BY `type`",
                    [$line['pid']]
                )),
                'the balance waits for a secondary'
            );
            $claim = $this->claimSegments(self::int($line['pid']), self::int($line['encounter']));
            $this->assertSame([], array_values(array_filter($claim, static fn (string $s): bool => str_starts_with($s, 'SBR*S') || str_starts_with($s, 'OI*'))), 'no other payer loop');
            $this->assertStringNotContainsString('G-' . $this->token, implode('~', $claim));

            // With an address it is a payer the claim can name, and the loop is there.
            $this->giveAddress($this->paperCompanyId);
            $claim = $this->claimSegments(self::int($line['pid']), self::int($line['encounter']));
            $this->assertNotSame([], array_values(array_filter($claim, static fn (string $s): bool => str_starts_with($s, 'SBR*S'))));
        } finally {
            if ($before === null) {
                QueryUtils::sqlStatementThrowException("DELETE FROM `gifford_payer_map` WHERE `mnemonic` = 'GENCOMM'");
            } else {
                $payers->set('GENCOMM', $before, new \DateTimeImmutable(self::NOW));
            }
        }
    }

    public function testAGenericPayerBehindAPayerOtherThanMedicareStillHolds(): void
    {
        $this->paperCompanyId = QueryUtils::generateId();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `ins_type_code`) VALUES (?, ?, '', 17)",
            [$this->paperCompanyId, 'Generic ' . $this->token]
        );
        $payers = new PayerMap();
        $before = $payers->insuranceCompanyId('GENCOMM');
        $payers->set('GENCOMM', $this->paperCompanyId, new \DateTimeImmutable(self::NOW));
        try {
            [$lineId] = $this->stage([$this->row([
                'ins2_rank' => '2',
                'ins2_mnemonic' => 'GENCOMM',
                'ins2_payer_name' => 'GENERIC COMMERCIAL',
                'ins2_member_id' => 'G-' . $this->token,
                'ins2_relate' => '18',
            ])]);
            $this->post();
            $this->assertSame('held', $this->line($lineId)['status']);
        } finally {
            if ($before === null) {
                QueryUtils::sqlStatementThrowException("DELETE FROM `gifford_payer_map` WHERE `mnemonic` = 'GENCOMM'");
            } else {
                $payers->set('GENCOMM', $before, new \DateTimeImmutable(self::NOW));
            }
        }
    }

    public function testAnAccidentVisitWithNoAccidentDateIsHeldUntilAPersonPostsItAnyway(): void
    {
        [$lineId] = $this->stage([$this->row(['enc_workcomp' => 'Y'])]);

        $this->assertSame(0, $this->post()->posted);
        $this->assertSame('held', $this->line($lineId)['status']);
        $this->assertSame(
            ["accident claim: Gifford did not send the accident date; post it anyway and add it on the encounter's Misc Billing Options, or skip it"],
            $this->problems($lineId)
        );

        // A person posts it anyway: the form has the cause and waits for its date.
        QueryUtils::sqlStatementThrowException('UPDATE `gifford_charge_line` SET `released` = 1 WHERE `id` = ?', [$lineId]);
        $this->assertSame(1, $this->post()->posted);
        $line = $this->line($lineId);
        $this->assertSame('posted', $line['status']);
        $options = QueryUtils::fetchRecords(
            'SELECT m.`employment_related`, m.`box_15_date_qual`, m.`date_initial_treatment`'
            . ' FROM `forms` AS f JOIN `form_misc_billing_options` AS m ON m.`id` = f.`form_id`'
            . " WHERE f.`encounter` = ? AND f.`formdir` = 'misc_billing_options'",
            [$line['encounter']]
        );
        $this->assertSame([['1', '', '']], array_map(static fn (array $r): array => array_values(array_map(self::text(...), $r)), $options));
    }

    public function testAChargeTakesTheVisitsFirstTwoDiagnoses(): void
    {
        [$first, $second, $third] = $this->diagnosisCodes(3);
        [$lineId] = $this->stage([$this->row(['enc_dx_codes' => "$first,$second,$third"])]);

        $this->post();

        $this->assertSame('posted', $this->line($lineId)['status']);
        $this->assertSame(
            [['ICD10', $first, ''], ['ICD10', $second, ''], ['CPT4', $this->code, "ICD10|$first:ICD10|$second:"]],
            $this->billed($lineId)
        );
    }

    public function testALungScreeningCtTakesTheSmokingStatusGiffordSentOrZ87891(): void
    {
        $this->price('71271', '26', '40.00');
        [$first, $second] = $this->diagnosisCodes(2);
        [$sent, $none] = $this->stage([
            // F17.210 past the two a charge takes: it replaces the second.
            $this->row(['chg_cpt' => '71271', 'chg_accession' => 'L' . $this->token, 'enc_dx_codes' => "$first,$second,F17.210"]),
            $this->row([
                'chg_cpt' => '71271', 'chg_accession' => 'M' . $this->token, 'enc_dx_codes' => "$first,$second",
                'pat_mrn' => $this->mrn . 'S', 'encounter_num' => 'GLS-' . $this->token,
            ]),
        ]);

        $this->assertSame(2, $this->post()->posted, implode('; ', [...$this->problems($sent), ...$this->problems($none)]));
        $this->assertSame(
            [['ICD10', $first, ''], ['ICD10', 'F17.210', ''], ['CPT4', '71271', "ICD10|$first:ICD10|F17.210:"]],
            $this->billed($sent)
        );
        $this->assertSame(
            [['ICD10', $first, ''], ['ICD10', 'Z87.891', ''], ['CPT4', '71271', "ICD10|$first:ICD10|Z87.891:"]],
            $this->billed($none)
        );
    }

    public function testALungScreeningCtWithAnUnclearNicotineCodeIsHeldUntilReleased(): void
    {
        $this->price('71271', '26', '40.00');
        [$first, $second] = $this->diagnosisCodes(2);
        [$lineId] = $this->stage([
            $this->row(['chg_cpt' => '71271', 'enc_dx_codes' => "$first,$second,F17.200"]),
        ]);

        $this->assertSame(0, $this->post()->posted);
        $this->assertSame('held', $this->line($lineId)['status']);
        $problems = $this->problems($lineId);
        $this->assertCount(1, $problems);
        $this->assertStringStartsWith(ChargePoster::SMOKING_PREFIX . ' 71271 needs F17.21-', $problems[0]);
        $this->assertStringContainsString('Gifford sent F17.200', $problems[0]);

        QueryUtils::sqlStatementThrowException('UPDATE gifford_charge_line SET released = 1 WHERE id = ?', [$lineId]);
        $this->assertSame(1, $this->post()->posted, implode('; ', $this->problems($lineId)));
        $this->assertSame(
            [['ICD10', $first, ''], ['ICD10', $second, ''], ['CPT4', '71271', "ICD10|$first:ICD10|$second:"]],
            $this->billed($lineId)
        );
    }

    public function testAnUnmappedPayerHoldsTheLineUntilItIsMapped(): void
    {
        [$lineId] = $this->stage([$this->row(['ins1_mnemonic' => 'NEW' . $this->token, 'ins1_payer_name' => 'NEW PLAN'])]);

        $this->post();
        $this->assertSame('held', $this->line($lineId)['status']);
        $this->assertSame(['payer NEW' . $this->token . ' (NEW PLAN) is not mapped to an insurance company'], $this->problems($lineId));

        (new PayerMap())->set('NEW' . $this->token, $this->companyId, new \DateTimeImmutable(self::NOW));
        $this->assertSame(1, $this->post()->posted);
        $this->assertSame('posted', $this->line($lineId)['status']);
    }

    public function testPricesPickTheProfessionalComponentOrTheBareCodeOrHold(): void
    {
        $this->price('73030', '26', '25.00');
        [$bare, $none, $tc, $gz] = $this->stage([
            $this->row(['chg_cpt' => $this->bareCode, 'chg_accession' => 'B' . $this->token]),
            // On a visit of its own, so its hold doesn't hold the others.
            $this->row(['chg_cpt' => 'V' . substr($this->token, 0, 4), 'chg_accession' => 'C' . $this->token, 'encounter_num' => 'GH-N' . $this->token]),
            // Gifford's TC says its own claim is technical only: the read is billed with 26.
            $this->row(['chg_cpt' => '73030', 'chg_mod1' => 'tc', 'chg_mod2' => 'LT', 'chg_accession' => 'D' . $this->token]),
            $this->row(['chg_mod1' => 'RT', 'chg_mod2' => 'gz', 'chg_accession' => 'E' . $this->token]),
        ]);

        // The GZ line holds its visit: the bare code and the TC line wait with it.
        $this->assertSame(0, $this->post()->posted);
        $this->assertSame(['held', 'held', 'held', 'held'], [$this->line($bare)['status'], $this->line($none)['status'], $this->line($tc)['status'], $this->line($gz)['status']]);
        $this->assertWaitsForItsVisit($bare, 1);
        $this->assertWaitsForItsVisit($tc, 1);
        $this->assertSame(['modifier GZ: Gifford expects a denial as not medically necessary, with no ABN; post it with GZ, or skip it'], $this->problems($gz));

        // A person releases the GZ line: it posts with the GZ kept, after the 26 and the side,
        // and the visit's other lines with it.
        QueryUtils::sqlStatementThrowException('UPDATE `gifford_charge_line` SET `released` = 1 WHERE `id` = ?', [$gz]);
        $this->assertSame(3, $this->post()->posted);
        $this->assertSame(['posted', 'posted', 'posted'], [$this->line($gz)['status'], $this->line($bare)['status'], $this->line($tc)['status']]);
        $this->assertSame(
            '26:LT',
            self::text(QueryUtils::fetchSingleValue('SELECT `modifier` FROM `billing` WHERE `id` = ?', 'modifier', [$this->line($tc)['billing_id']]))
        );
        $this->assertSame(
            '26:RT:GZ',
            self::text(QueryUtils::fetchSingleValue('SELECT `modifier` FROM `billing` WHERE `id` = ?', 'modifier', [$this->line($gz)['billing_id']]))
        );
        $this->assertSame(['', '80.00'], self::text2(QueryUtils::querySingleRow('SELECT `modifier`, `fee` FROM `billing` WHERE `id` = ?', [$this->line($bare)['billing_id']])));
        $this->assertSame(['no price for CPT4 V' . substr($this->token, 0, 4)], $this->problems($none));
    }

    public function testAnUnknownRenderingProviderOrMixedPlacesOfServiceHold(): void
    {
        [$stranger] = $this->stage([$this->row(['prov_rend_npi' => '1111111112', 'encounter_num' => 'GH-X' . $this->token])]);
        [$office, $hospital] = $this->stage([
            $this->row(['chg_pos' => '11', 'chg_accession' => 'E' . $this->token]),
            $this->row(['chg_pos' => '22', 'chg_accession' => 'F' . $this->token]),
        ]);

        $this->post();
        $this->assertSame(['held', 'held', 'held'], [$this->line($stranger)['status'], $this->line($office)['status'], $this->line($hospital)['status']]);
        $this->assertSame(['rendering NPI 1111111112 is not a provider on this site'], $this->problems($stranger));
        $this->assertSame(['the visit\'s lines have different places of service: 11, 22'], $this->problems($office));
        $this->assertSame(['the visit\'s lines have different places of service: 11, 22'], $this->problems($hospital));
    }

    public function testALineWithNoReferringNpiIsHeldUntilAPersonPostsItAnyway(): void
    {
        [$blank, $short] = $this->stage([
            $this->row(['prov_ref_npi' => '']),
            $this->row(['prov_ref_npi' => '12345', 'encounter_num' => 'V2' . $this->token, 'chg_accession' => 'R' . $this->token, 'chg_dos' => '08/21/2026']),
        ]);

        $this->assertSame(0, $this->post()->posted);
        $this->assertSame(['held', 'held'], [$this->line($blank)['status'], $this->line($short)['status']]);
        $this->assertSame(
            ['no referring provider: prov_ref_npi "" is not a 10-digit NPI; post it anyway and add the referring provider on the encounter, or skip it'],
            $this->problems($blank)
        );
        $this->assertSame(
            ['no referring provider: prov_ref_npi "12345" is not a 10-digit NPI; post it anyway and add the referring provider on the encounter, or skip it'],
            $this->problems($short)
        );

        // A person posts the first anyway: its encounter has no referring provider.
        QueryUtils::sqlStatementThrowException('UPDATE `gifford_charge_line` SET `released` = 1 WHERE `id` = ?', [$blank]);
        $this->assertSame(1, $this->post()->posted);
        $this->assertSame(['posted', 'held'], [$this->line($blank)['status'], $this->line($short)['status']]);
        $encounter = QueryUtils::querySingleRow(
            'SELECT `referring_provider_id` FROM `form_encounter` WHERE `pid` = ? AND `encounter` = ?',
            [$this->line($blank)['pid'], $this->line($blank)['encounter']]
        );
        $this->assertIsArray($encounter);
        $this->assertSame('0', self::text($encounter['referring_provider_id']));
    }

    public function testALaterFileAddsToTheVisitAndCatchesDuplicatesAndCorrections(): void
    {
        [$first] = $this->stage([$this->row()]);
        $this->post();
        $encounter = $this->line($first)['encounter'];

        [$same, $changed, $another] = $this->stage([
            $this->row(),
            $this->row(['chg_units' => '3']),
            $this->row(['chg_cpt' => $this->bareCode, 'chg_accession' => 'G' . $this->token]),
        ]);
        $result = $this->post();

        // The corrected re-send holds the visit: the new exam waits with it.
        $this->assertSame([0, 1, 0], [$result->posted, $result->duplicates, $result->encountersCreated]);
        $this->assertSame('held', $this->line($changed)['status']);
        $this->assertWaitsForItsVisit($another, 1);
        $this->assertSame('duplicate', $this->line($same)['status']);
        $this->assertSame(
            ['corrected re-send? accession A' . $this->token . ' was posted from an earlier file as ' . $this->code . ' x1; post this line too, or skip it'],
            $this->problems($changed)
        );

        // A person releases the corrected line: both post, on the visit's encounter.
        QueryUtils::sqlStatementThrowException('UPDATE `gifford_charge_line` SET `released` = 1 WHERE `id` = ?', [$changed]);
        $this->assertSame(2, $this->post()->posted);
        $this->assertSame(['posted', 'posted'], [$this->line($changed)['status'], $this->line($another)['status']]);
        $this->assertSame($encounter, $this->line($another)['encounter'], 'the same visit and date reuse the encounter');
        $this->assertCount(2, QueryUtils::fetchRecords("SELECT 1 FROM `billing` WHERE `encounter` = ? AND `code_type` = 'ICD10'", [$encounter]), 'diagnoses are not added twice');
    }

    public function testTheColumn2CodeOfAnNcciPairWaitsForAPersonAndPostsWith59(): void
    {
        $this->cciEdit($this->code, $this->bareCode, '1');
        [$column1, $column2, $otherDay, $distinct] = $this->stage([
            $this->row(),
            $this->row(['chg_cpt' => $this->bareCode, 'chg_mod1' => 'RT', 'chg_accession' => 'H' . $this->token]),
            // The same pair on another day, the column 2 code alone that day: no 59, not held.
            $this->row(['chg_cpt' => $this->bareCode, 'chg_dos' => '08/21/2026', 'enc_admit_date' => '08/21/2026', 'chg_accession' => 'I' . $this->token]),
            // Gifford's own XU is kept: nothing is added and nobody is asked.
            $this->row(['chg_dos' => '08/22/2026', 'enc_admit_date' => '08/22/2026', 'chg_accession' => 'J' . $this->token]),
        ]);
        [$withXu] = $this->stage([
            $this->row(['chg_cpt' => $this->bareCode, 'chg_mod1' => 'XU', 'chg_dos' => '08/22/2026', 'enc_admit_date' => '08/22/2026', 'chg_accession' => 'K' . $this->token]),
        ]);

        // One exam or two is a person's call: the column 2 line is held, its visit's column 1
        // line waits with it, the other days post.
        $this->assertSame(3, $this->post()->posted);
        $this->assertSame(['held', 'held'], [$this->line($column1)['status'], $this->line($column2)['status']]);
        $this->assertWaitsForItsVisit($column1, 1);
        $this->assertSame(
            ['NCCI pair: ' . $this->bareCode . ' and ' . $this->code . ' for this patient on 2026-08-20: one exam or two?'
                . ' Post it with 59 when it was a distinct service (another session or site), or skip it'],
            $this->problems($column2)
        );
        $held = array_values(array_filter(
            (new ReviewRepository(new ChargeRowParser(), new PayerMap()))->heldLines(),
            static fn (HeldLine $l): bool => $l->id === $column2
        ));
        $this->assertSame([true, false], [$held[0]->cciPair, $held[0]->cci], 'the review page offers Post with 59');
        $this->assertSame(0, $this->post()->posted, 'it stays held on the next run');

        // A person says it was a distinct service: the pair posts together.
        $this->assertTrue((new ReviewRepository(new ChargeRowParser(), new PayerMap()))->release($column2, new \DateTimeImmutable(self::NOW)));
        $this->assertSame(2, $this->post()->posted);
        $this->assertSame($this->line($column1)['encounter'], $this->line($column2)['encounter']);
        $this->assertSame(
            ['26', 'RT:59', '', '26', 'XU'],
            array_map($this->billedModifier(...), [$column1, $column2, $otherDay, $distinct, $withXu])
        );
    }

    public function testAnNcciPairThatAllowsNoModifierHoldsTheColumn2Line(): void
    {
        $this->cciEdit($this->code, $this->bareCode, '0');
        [$column1, $column2] = $this->stage([
            $this->row(),
            $this->row(['chg_cpt' => $this->bareCode, 'chg_accession' => 'H' . $this->token]),
        ]);

        $this->assertSame(0, $this->post()->posted);
        $this->assertSame(['held', 'held'], [$this->line($column1)['status'], $this->line($column2)['status']]);
        $this->assertWaitsForItsVisit($column1, 1);
        $this->assertSame(
            ['NCCI: ' . $this->bareCode . ' is not billed with ' . $this->code . ' for this patient on 2026-08-20 (no modifier allowed); post it anyway, or skip it'],
            $this->problems($column2)
        );

        // A person posts it anyway: as sent, no 59, with the column 1 line.
        QueryUtils::sqlStatementThrowException('UPDATE `gifford_charge_line` SET `released` = 1 WHERE `id` = ?', [$column2]);
        $this->assertSame(2, $this->post()->posted);
        $this->assertSame('posted', $this->line($column1)['status']);
        $this->assertSame('', $this->billedModifier($column2));
    }

    public function testAPostedColumn2CodeMissingIts59HoldsTheNewLineUntilItIsAdded(): void
    {
        $this->cciEdit($this->code, $this->bareCode, '1');
        [$column2] = $this->stage([$this->row(['chg_cpt' => $this->bareCode, 'chg_accession' => 'H' . $this->token])]);
        $this->assertSame(1, $this->post()->posted);
        $this->assertSame('', $this->billedModifier($column2), 'alone that day, it posted without 59');

        [$column1] = $this->stage([$this->row()]);
        $this->assertSame(0, $this->post()->posted);
        $this->assertSame(
            ['NCCI: ' . $this->bareCode . ', already posted for this patient on 2026-08-20, needs modifier 59 to be billed with ' . $this->code
                . '; add it in the fee sheet and this line posts on the next run, or post it anyway, or skip it'],
            $this->problems($column1)
        );

        // A person adds 59 to the earlier charge in the fee sheet.
        QueryUtils::sqlStatementThrowException("UPDATE `billing` SET `modifier` = '59' WHERE `id` = ?", [$this->line($column2)['billing_id']]);
        $this->assertSame(1, $this->post()->posted);
        $this->assertSame('26', $this->billedModifier($column1));
    }

    public function testAnNcciPairOnOppositeSidesWaitsTooAndTakesIts59AfterTheSide(): void
    {
        // Stephen 2026-11-18: LT and RT don't replace the 59; it goes after the side
        // (73223-LT with 73221-RT: 73221 as 26:RT:59).
        $this->cciEdit($this->code, $this->bareCode, '1');
        [$leftColumn1, $rightColumn2, $both1, $both2] = $this->stage([
            $this->row(['chg_mod1' => 'LT']),
            $this->row(['chg_cpt' => $this->bareCode, 'chg_mod1' => 'RT', 'chg_accession' => 'H' . $this->token]),
            $this->row(['chg_mod1' => '50', 'chg_dos' => '08/22/2026', 'enc_admit_date' => '08/22/2026', 'chg_accession' => 'K' . $this->token]),
            $this->row(['chg_cpt' => $this->bareCode, 'chg_mod1' => 'LT', 'chg_dos' => '08/22/2026', 'enc_admit_date' => '08/22/2026', 'chg_accession' => 'L' . $this->token]),
        ]);

        // Each column 1 line waits with its visit's column 2 line.
        $this->assertSame(0, $this->post()->posted);
        $review = new ReviewRepository(new ChargeRowParser(), new PayerMap());
        $this->assertTrue($review->release($rightColumn2, new \DateTimeImmutable(self::NOW)));
        $this->assertTrue($review->release($both2, new \DateTimeImmutable(self::NOW)));
        $this->assertSame(4, $this->post()->posted);
        $this->assertSame(
            ['26:LT', 'RT:59', '26:50', 'LT:59'],
            array_map($this->billedModifier(...), [$leftColumn1, $rightColumn2, $both1, $both2])
        );
    }

    public function testTheSameCodeTwiceInOneFileIsHeldAsARepeatUntilPostedWith76(): void
    {
        // Two chest x-rays the same day, sent without 76/77: a repeat, or a duplicate.
        [$first, $second] = $this->stage([$this->row(), $this->row()]);

        $result = $this->post();

        $this->assertSame([0, 0], [$result->posted, $result->duplicates]);
        $this->assertSame(['held', 'held'], [$this->line($first)['status'], $this->line($second)['status']]);
        $this->assertWaitsForItsVisit($first, 1);
        $this->assertSame([$this->repeatProblem('A' . $this->token)], $this->problems($second));

        // A person posts it as a repeat by the same physician.
        QueryUtils::sqlStatementThrowException(
            "UPDATE `gifford_charge_line` SET `released` = 1, `added_modifier` = '76' WHERE `id` = ?",
            [$second]
        );
        $this->assertSame(2, $this->post()->posted);
        $this->assertSame(
            ['26:76', '125.50'],
            self::text2(QueryUtils::querySingleRow('SELECT `modifier`, `fee` FROM `billing` WHERE `id` = ?', [$this->line($second)['billing_id']]))
        );
    }

    public function testARepeatGiffordMarkedWith76Posts(): void
    {
        [$first, $second] = $this->stage([$this->row(), $this->row(['chg_mod1' => '76'])]);

        $this->assertSame(2, $this->post()->posted);
        $this->assertSame(
            ['26', '26:76'],
            [
                self::text2(QueryUtils::querySingleRow('SELECT `modifier` FROM `billing` WHERE `id` = ?', [$this->line($first)['billing_id']]))[0] ?? '',
                self::text2(QueryUtils::querySingleRow('SELECT `modifier` FROM `billing` WHERE `id` = ?', [$this->line($second)['billing_id']]))[0] ?? '',
            ]
        );
    }

    public function testTheSameCodeOnAnotherAccessionFromALaterFileIsHeldAsARepeat(): void
    {
        $this->stage([$this->row()]);
        $this->post();
        [$later] = $this->stage([$this->row(['chg_accession' => 'Z' . $this->token])]);

        $this->post();

        $this->assertSame('held', $this->line($later)['status']);
        $this->assertSame([$this->repeatProblem('A' . $this->token)], $this->problems($later));
    }

    public function testTwoCodesOnOneAccessionInOneFileBothPost(): void
    {
        [$study, $other] = $this->stage([$this->row(), $this->row(['chg_cpt' => $this->bareCode])]);

        $this->assertSame(2, $this->post()->posted);
        $this->assertSame(['posted', 'posted'], [$this->line($study)['status'], $this->line($other)['status']]);

        // A line added to that file later with one of those codes again is a possible
        // repeat, and the file's other code is not taken for a corrected re-send.
        $repeat = QueryUtils::sqlInsert(
            "INSERT INTO `gifford_charge_line` (`batch_id`, `line_number`, `visit_number`, `mrn`, `accession`, `date_of_service`,"
            . " `code`, `raw_json`, `problems_json`, `status`, `updated_at`)"
            . " SELECT `batch_id`, 9, `visit_number`, `mrn`, `accession`, `date_of_service`, `code`, `raw_json`, '[]', 'staged', `updated_at`"
            . " FROM `gifford_charge_line` WHERE `id` = ?",
            [$other]
        );
        $this->post();
        $this->assertSame('held', $this->line($repeat)['status']);
        $this->assertSame(
            ['repeat procedure? CPT4 ' . $this->bareCode . ' is also on accession A' . $this->token . ' for this patient on 2026-08-20;'
                . ' post it with modifier 76 (same physician) or 77 (another physician), or skip it if it is a duplicate'],
            $this->problems($repeat)
        );
    }

    public function testTheSameCodeOnTheRightAndLeftPostsBoth(): void
    {
        // A shoulder x-ray on each side: two procedures, not a repeat.
        [$right, $left] = $this->stage([$this->row(['chg_mod1' => 'RT']), $this->row(['chg_mod1' => 'LT'])]);

        $this->assertSame(2, $this->post()->posted);
        $this->assertSame(
            ['26:RT', '26:LT'],
            [
                self::text2(QueryUtils::querySingleRow('SELECT `modifier` FROM `billing` WHERE `id` = ?', [$this->line($right)['billing_id']]))[0] ?? '',
                self::text2(QueryUtils::querySingleRow('SELECT `modifier` FROM `billing` WHERE `id` = ?', [$this->line($left)['billing_id']]))[0] ?? '',
            ]
        );

        // The left side again from a later file is a possible repeat of the left one only.
        [$again] = $this->stage([$this->row(['chg_mod1' => 'LT', 'chg_accession' => 'Z' . $this->token])]);
        $this->post();
        $this->assertSame('held', $this->line($again)['status']);
        $this->assertSame([$this->repeatProblem('A' . $this->token)], $this->problems($again));
    }

    public function testBilateralAfterOneSideIsHeldAsARepeat(): void
    {
        [, $both] = $this->stage([$this->row(['chg_mod1' => 'RT']), $this->row(['chg_mod1' => '50'])]);

        $this->post();

        $this->assertSame('held', $this->line($both)['status']);
        $this->assertSame([$this->repeatProblem('A' . $this->token)], $this->problems($both));
    }

    public function testAnAddOnWaitsForItsParent(): void
    {
        // The add-on ($bareCode) needs $code, which Gifford sends in a later file.
        $addOns = $this->addOns();
        [$addOn] = $this->stage([$this->row(['chg_cpt' => $this->bareCode])]);

        $this->post($addOns);
        $this->assertSame('held', $this->line($addOn)['status']);
        $this->assertSame(
            ['add-on code ' . $this->bareCode . ' is billed with ' . $this->code . ', which is not billed for this patient on 2026-08-20;'
                . ' it posts once that is, or skip it'],
            $this->problems($addOn)
        );

        [$parent] = $this->stage([$this->row(['chg_accession' => 'Z' . $this->token])]);
        $this->post($addOns);
        $this->assertSame(['posted', 'posted'], [$this->line($addOn)['status'], $this->line($parent)['status']]);
        $this->assertSame($this->line($parent)['encounter'], $this->line($addOn)['encounter']);
    }

    public function testAnAddOnPostsWithItsParentFromTheSameFileOrAlreadyPosted(): void
    {
        $addOns = $this->addOns();
        // The add-on comes first in the file.
        [$addOn, $parent] = $this->stage([
            $this->row(['chg_cpt' => $this->bareCode]),
            $this->row(['chg_accession' => 'Z' . $this->token]),
        ]);
        $this->post($addOns);
        $this->assertSame(['posted', 'posted'], [$this->line($addOn)['status'], $this->line($parent)['status']]);

        // The parent's add-on sent again later, on another day's visit, waits for that day's parent.
        [$otherDay] = $this->stage([$this->row(['chg_cpt' => $this->bareCode, 'chg_dos' => '08/21/2026', 'enc_admit_date' => '08/21/2026', 'chg_accession' => 'Y' . $this->token])]);
        $this->post($addOns);
        $this->assertSame('held', $this->line($otherDay)['status']);
    }

    public function testANewPatientGetsTheGuarantorAndEmployer(): void
    {
        [$line] = $this->stage([$this->row(self::guarantorAndEmployer())]);

        $this->post();

        $pid = $this->line($line)['pid'];
        $this->assertSame(
            ['Pat Parent', '9 Elm St', 'Barre', 'VT', '05641'],
            self::text2(QueryUtils::querySingleRow(
                'SELECT `guardiansname`, `guardianaddress`, `guardiancity`, `guardianstate`, `guardianpostalcode` FROM `patient_data` WHERE `pid` = ?',
                [$pid]
            ))
        );
        $this->assertSame(
            [['name' => 'Target', 'street' => '1 Store Rd', 'city' => 'Berlin']],
            QueryUtils::fetchRecords('SELECT `name`, `street`, `city` FROM `employer_data` WHERE `pid` = ?', [$pid])
        );
    }

    public function testANewerFileUpdatesThePatientAndKeepsTheOldAddress(): void
    {
        [$first] = $this->stage([$this->row(self::guarantorAndEmployer())]);
        $this->post();
        $pid = $this->line($first)['pid'];

        $this->stage([$this->row([
            'encounter_num' => 'GH-2' . $this->token,
            'chg_dos' => '09/10/2026',
            'enc_admit_date' => '09/10/2026',
            'chg_accession' => 'N' . $this->token,
            'pat_addr1' => '2 New Rd',
            'pat_city' => 'Bethel',
            'pat_zip' => '05032',
            'pat_phone' => '802-555-0100',
            // The patient as guarantor, first and last swapped as in some of Gifford's rows.
            'guar_last' => 'Ann',
            'guar_first' => 'Testpatient',
            'emp_name' => 'Retired',
        ])]);
        $this->post();

        $this->assertSame(
            ['2 New Rd', 'Bethel', '05032', '802-555-0100', ''],
            self::text2(QueryUtils::querySingleRow(
                'SELECT `street`, `city`, `postal_code`, `phone_home`, `guardiansname` FROM `patient_data` WHERE `pid` = ?',
                [$pid]
            ))
        );
        $this->assertSame(
            [['line1' => '1 Main St', 'city' => 'Randolph', 'zip' => '05060', 'use' => 'old', 'status' => 'I', 'inactivated_reason' => 'Moved']],
            QueryUtils::fetchRecords(
                'SELECT a.`line1`, a.`city`, a.`zip`, ca.`use`, ca.`status`, ca.`inactivated_reason` FROM `contact` AS c'
                . ' JOIN `contact_address` AS ca ON ca.`contact_id` = c.`id` JOIN `addresses` AS a ON a.`id` = ca.`address_id`'
                . " WHERE c.`foreign_table_name` = 'patient_data' AND c.`foreign_id` = ?",
                [$pid]
            )
        );
        $this->assertSame(
            ['Target', 'Retired'],
            QueryUtils::fetchTableColumn('SELECT `name` FROM `employer_data` WHERE `pid` = ? ORDER BY `id`', 'name', [$pid])
        );
    }

    public function testAnOlderFileArrivingLateLeavesThePatientAlone(): void
    {
        [$newer] = $this->stage([$this->row([
            'chg_dos' => '09/10/2026',
            'enc_admit_date' => '09/10/2026',
            'pat_addr1' => '2 New Rd',
            'pat_city' => 'Bethel',
        ])]);
        $this->post();
        $pid = $this->line($newer)['pid'];

        $this->stage([$this->row(['encounter_num' => 'GH-0' . $this->token, 'chg_accession' => 'O' . $this->token])]);
        $this->post();

        $this->assertSame(['2 New Rd', 'Bethel'], self::text2(QueryUtils::querySingleRow('SELECT `street`, `city` FROM `patient_data` WHERE `pid` = ?', [$pid])));
        $this->assertSame([], QueryUtils::fetchRecords("SELECT 1 FROM `contact` WHERE `foreign_table_name` = 'patient_data' AND `foreign_id` = ?", [$pid]));
    }

    public function testAPatientMovedToRailroadMedicareKeepsItWhileGiffordSendsMedicare(): void
    {
        QueryUtils::sqlStatementThrowException('UPDATE `insurance_companies` SET `ins_type_code` = 2 WHERE `id` = ?', [$this->companyId]);
        $railroad = $this->otherPayer(RailroadMedicare::PAYER_ID);
        QueryUtils::sqlStatementThrowException('UPDATE `insurance_companies` SET `ins_type_code` = 2 WHERE `id` = ?', [$railroad]);
        [$first] = $this->stage([$this->row()]);
        $this->post();
        $pid = $this->line($first)['pid'];

        // Medicare denied it as the RRB's: a person moves the policy to Railroad Medicare.
        QueryUtils::sqlStatementThrowException('UPDATE `insurance_data` SET `provider` = ? WHERE `pid` = ? AND `type` = \'primary\'', [$railroad, $pid]);

        // Gifford sends the next visit as Medicare, same member id: it stays Railroad Medicare.
        [$next] = $this->stage([$this->laterVisit('H', '09/10/2026')]);
        $this->assertSame(1, $this->post()->posted);
        $policies = static fn (): array => array_map(
            static fn (array $p): array => array_values(array_map(static fn (mixed $v): ?string => $v === null ? null : self::text($v), $p)),
            QueryUtils::fetchRecords('SELECT `provider`, `policy_number`, `date`, `date_end` FROM `insurance_data` WHERE `pid` = ? ORDER BY `date`', [$pid])
        );
        $this->assertSame([[(string) $railroad, '38097', '2026-08-20', null]], $policies(), 'the policy a person corrected is left alone');
        $this->assertSame('posted', $this->line($next)['status']);

        // A different member id is a new policy: Medicare, as Gifford sent it.
        $this->stage([$this->laterVisit('I', '10/01/2026', ['ins1_member_id' => 'NEWMBI'])]);
        $this->assertSame(1, $this->post()->posted);
        $this->assertSame(
            [[(string) $railroad, '38097', '2026-08-20', '2026-09-30'], [(string) $this->companyId, 'NEWMBI', '2026-10-01', null]],
            $policies()
        );
    }

    public function testANewPayerStartsANewPolicyAndEndsTheOldOne(): void
    {
        [$first] = $this->stage([$this->row()]);
        $this->post();
        $pid = $this->line($first)['pid'];
        $this->stage([$this->row([
            'encounter_num' => 'GH-2' . $this->token,
            'chg_dos' => '09/10/2026',
            'enc_admit_date' => '09/10/2026',
            'chg_accession' => 'H' . $this->token,
            'ins1_member_id' => 'NEWID',
        ])]);

        $this->post();

        $policies = QueryUtils::fetchRecords('SELECT `policy_number`, `date`, `date_end` FROM `insurance_data` WHERE `pid` = ? ORDER BY `date`', [$pid]);
        $this->assertSame([
            ['policy_number' => '38097', 'date' => '2026-08-20', 'date_end' => '2026-09-09'],
            ['policy_number' => 'NEWID', 'date' => '2026-09-10', 'date_end' => null],
        ], $policies);
    }

    public function testAMedicareChestCtIsHeldForItsMeasureAnswersAndPostsWithTheGCodes(): void
    {
        QueryUtils::sqlStatementThrowException('UPDATE `insurance_companies` SET `ins_type_code` = 2 WHERE `id` = ?', [$this->companyId]);
        $this->price('71250', '26', '90.00');
        [$lineId, $other] = $this->stage([
            $this->row(['chg_cpt' => '71250']),
            $this->row(['chg_cpt' => $this->bareCode, 'chg_accession' => 'B' . $this->token]),
        ]);
        $result = $this->post();
        // held and measures count every pending line in the database, this test's and others'.
        $this->assertSame(0, $result->posted, 'the CT waits for its answers, the other line of the visit with it');
        $this->assertGreaterThanOrEqual(1, $result->measures);
        $this->assertSame(['held', 'held'], [$this->line($lineId)['status'], $this->line($other)['status']]);
        $this->assertWaitsForItsVisit($other, 1);
        $this->assertSame([MeasureRepository::PROBLEM], $this->problems($lineId));
        $measure = QueryUtils::querySingleRow('SELECT * FROM `gifford_measure` WHERE `line_id` = ?', [$lineId]);
        $this->assertIsArray($measure);
        $this->assertSame(['364,405,406', 'pending', ''], [$measure['measures'], $measure['status'], self::text($measure['billing_id'])]);

        $repository = new MeasureRepository();
        $pending = array_values(array_filter($repository->pending(), fn ($p): bool => $p->mrn === $this->mrn));
        $this->assertCount(1, $pending);
        $this->assertSame(
            ['71250', '', 'A' . $this->token, ['I50.20', 'Z95.811'], [Measure::M364, Measure::M405, Measure::M406], 'Reader, Ray', 'Testpatient, Ann', []],
            [$pending[0]->code, $pending[0]->modifiers, $pending[0]->accession, $pending[0]->diagnoses, $pending[0]->measures, $pending[0]->reader, $pending[0]->patientName, $pending[0]->otherProblems]
        );
        $this->assertSame(0, $this->post()->posted, 'still held on the next run');

        $measureId = self::int($measure['id']);
        $now = new \DateTimeImmutable(self::NOW);
        $this->assertFalse($repository->answer($measureId, ['364' => 1, '405' => 0], 7, $now), 'every measure needs an answer');
        $this->assertFalse($repository->answer($measureId, ['364' => 1, '405' => 9, '406' => 2], 7, $now), 'an unknown answer is refused');
        $this->assertTrue($repository->answer($measureId, ['364' => 1, '405' => 0, '406' => 2], 7, $now));
        $this->assertFalse($repository->answer($measureId, ['364' => 1, '405' => 0, '406' => 2], 7, $now), 'answered once');
        $this->assertSame([], array_filter($repository->pending(), fn ($p): bool => $p->mrn === $this->mrn));

        // Answered, the CT posts with its G-codes and the line that waited, on one claim.
        $this->assertSame(2, $this->post()->posted);
        $line = $this->line($lineId);
        $this->assertSame(['posted', self::text($this->line($other)['encounter'])], [$line['status'], self::text($line['encounter'])], 'into the visit\'s encounter');
        $billing = QueryUtils::fetchRecords(
            // The site may price 71250 itself, so its text and fee aren't this test's.
            'SELECT `code_type`, `code`, IF(`code_type` = \'HCPCS\', `code_text`, \'\') AS `text`, `modifier`, `fee` <> 0 AS `priced`,'
            . ' `authorized`, `justify`, `provider_id`, `user` FROM `billing`'
            . ' WHERE `encounter` = ? AND `code_type` <> \'ICD10\' AND `id` >= ? AND `id` <> ? ORDER BY `id`',
            [$line['encounter'], $line['billing_id'], $this->line($other)['billing_id']]
        );
        $this->assertSame([
            ['CPT4', '71250', '', '26', '1', '1', 'ICD10|I50.20:ICD10|Z95.811:', (string) $this->providerId, ''],
            ['HCPCS', 'G9551', 'Final report: no incidentally found lesion noted', '', '0', '1', 'ICD10|I50.20:ICD10|Z95.811:', (string) $this->providerId, '7'],
            ['HCPCS', 'G9555', 'Follow-up imaging recommended for a documented medical reason', '', '0', '1', 'ICD10|I50.20:ICD10|Z95.811:', (string) $this->providerId, '7'],
            ['HCPCS', 'G9552', 'Incidental thyroid nodule under 1.0 cm noted', '', '0', '1', 'ICD10|I50.20:ICD10|Z95.811:', (string) $this->providerId, '7'],
        ], array_map(static fn (array $r): array => array_values(array_map(self::text(...), $r)), $billing));
        $posted = QueryUtils::querySingleRow('SELECT * FROM `gifford_measure` WHERE `id` = ?', [$measureId]);
        $this->assertIsArray($posted);
        $this->assertSame(
            ['{"364":1,"405":0,"406":2}', 'answered', self::NOW, '7', self::text($line['billing_id']), self::text($line['pid']), self::text($line['encounter'])],
            [$posted['answers_json'], $posted['status'], $posted['answered_at'], self::text($posted['answered_by']), self::text($posted['billing_id']), self::text($posted['pid']), self::text($posted['encounter'])]
        );

        $rows = array_values(array_filter(
            $repository->acrRows(new \DateTimeImmutable('2026-08-01'), new \DateTimeImmutable('2026-08-20')),
            fn ($r): bool => $r->patientId === $this->mrn
        ));
        $this->assertCount(1, $rows, 'only the registry measure, 364, makes an ACR row');
        $this->assertSame(
            '1.1,107816,08/20/2026,,' . $this->renderingNpi . ',' . $this->mrn . ',62,F,364,71250,I5020,G9345,A' . $this->token,
            $rows[0]->line('107816', '')
        );
        $this->assertSame([], array_filter($repository->acrRows(new \DateTimeImmutable('2026-08-21'), new \DateTimeImmutable('2026-08-31')), fn ($r): bool => $r->patientId === $this->mrn));
    }

    public function testAHeldMeasureOffersAnAddendumRequestToTheReadersEmail(): void
    {
        QueryUtils::sqlStatementThrowException('UPDATE `insurance_companies` SET `ins_type_code` = 2 WHERE `id` = ?', [$this->companyId]);
        $this->price('74177', '26', '90.00');
        [$lineId] = $this->stage([$this->row(['chg_cpt' => '74177'])]);
        $this->post();
        $this->assertSame('held', $this->line($lineId)['status']);

        $repository = new MeasureRepository();
        $pending = array_values(array_filter($repository->pending(), static fn ($p): bool => $p->lineId === $lineId));
        $this->assertCount(1, $pending);
        $this->assertSame($this->renderingNpi, $pending[0]->readerNpi);
        $this->assertSame('', $repository->readerEmail($this->renderingNpi), 'no email on the user yet');

        QueryUtils::sqlStatementThrowException("UPDATE `users` SET `email` = 'ray@example.org' WHERE `id` = ?", [$this->providerId]);
        $this->assertSame('ray@example.org', $repository->readerEmail($this->renderingNpi));
        $this->assertSame('', $repository->readerEmail(''));

        $request = AddendumRequest::for($pending[0], $repository->readerEmail($this->renderingNpi), new \DateTimeImmutable('2026-09-01'));
        $this->assertSame('ray@example.org', $request->to);
        $this->assertSame('Addendum request: accession A' . $this->token . ', DOS 08/20/2026', $request->subject);
        $this->assertStringContainsString(AddendumRequest::ask(Measure::M405), $request->body);
        $this->assertStringNotContainsString('Testpatient', $request->body, 'no patient name');

        // The measures page compiles with it.
        $twig = ServiceContainer::getTwig();
        $loader = $twig->getLoader();
        $this->assertInstanceOf(FilesystemLoader::class, $loader);
        $loader->addPath(__DIR__ . '/../../../../../interface/modules/custom_modules/oe-module-gifford-charges/templates', 'gifford');
        $twig->load('@gifford/measures.html.twig');
    }

    public function testASureNoFindingAnswersTheMeasureAndAFindingWaitsForTheCoder(): void
    {
        QueryUtils::sqlStatementThrowException('UPDATE `insurance_companies` SET `ins_type_code` = 2 WHERE `id` = ?', [$this->companyId]);
        $this->price('71250', '26', '90.00');
        $this->price('74177', '26', '90.00');
        [$chest, $abdomen] = $this->stage([
            $this->row(['chg_cpt' => '71250']),
            $this->row(['chg_cpt' => '74177', 'chg_accession' => 'B' . $this->token]),
        ]);
        $repository = new MeasureRepository();
        $now = new \DateTimeImmutable(self::NOW);
        $sure = static fn (Measure $m, int $answer = 0, string $confidence = 'high'): MeasureSuggestion
            => new MeasureSuggestion($m, $answer, $confidence, 'The kidneys are unremarkable.', 'Nothing noted.');
        $before = $repository->tally();

        // The chest CT's answers were read before any posting run: it is never held for them.
        $repository->saveSuggestions('A' . $this->token, [$sure(Measure::M364), $sure(Measure::M405), $sure(Measure::M406)], 'run-1', $now);
        // The abdomen's: no nodule, but a renal cyst the report says nothing more about.
        $repository->saveSuggestions('B' . $this->token, [$sure(Measure::M364), $sure(Measure::M405, 3, 'medium')], 'run-1', $now);
        $this->assertSame(0, $repository->applySuggestions('A' . $this->token, $now), 'no measure row yet');

        $this->post();

        // The chest CT needs no coder, but waits for its visit's abdomen, which does.
        $this->assertSame(['held', 'held'], [$this->line($chest)['status'], $this->line($abdomen)['status']]);
        $this->assertWaitsForItsVisit($chest, 1);
        $this->assertSame([MeasureRepository::PROBLEM], $this->problems($abdomen));

        // The coder sees what was read for the abdomen, and the answer is still theirs.
        $pending = array_values(array_filter($repository->pending(), fn ($p): bool => $p->mrn === $this->mrn));
        $this->assertCount(1, $pending);
        $shown = $pending[0]->suggestions;
        $this->assertSame(
            [0, 'high', true, 3, 'medium', false, 'Lesion, follow-up imaging recommended or not addressed (performance not met)'],
            [$shown['364']->answer, $shown['364']->confidence, $shown['364']->standsAlone(), $shown['405']->answer, $shown['405']->confidence, $shown['405']->standsAlone(), $shown['405']->label()]
        );
        $this->assertSame(1, $repository->tally()['automatic'] - $before['automatic']);

        // A later reading that is sure of no lesion answers the held line; the coder's answers are never replaced.
        $repository->saveSuggestions('B' . $this->token, [$sure(Measure::M364), $sure(Measure::M405)], 'run-2', $now);
        $this->assertSame(1, $repository->applySuggestions('B' . $this->token, $now));
        $this->assertSame(0, $repository->applySuggestions('B' . $this->token, $now), 'answered once');
        $this->assertSame(2, $this->post()->posted);
        $this->assertSame(['posted', 'posted'], [$this->line($chest)['status'], $this->line($abdomen)['status']]);
        $row = QueryUtils::querySingleRow('SELECT * FROM `gifford_measure` WHERE `line_id` = ?', [$chest]);
        $this->assertIsArray($row);
        $this->assertSame(['answered', '{"364":0,"405":0,"406":0}', 0], [$row['status'], $row['answers_json'], self::int($row['answered_by'])]);
        $codes = QueryUtils::fetchTableColumn(
            "SELECT `code` FROM `billing` WHERE `encounter` = ? AND `code_type` = 'HCPCS' AND `activity` = 1 ORDER BY `id`",
            'code',
            [$this->line($chest)['encounter']]
        );
        // The chest CT's no lesion and no thyroid nodule, then the abdomen's no lesion; 364 sends nothing.
        $this->assertSame(['G9551', 'G9557', 'G9551'], $codes);
    }

    public function testAChargeWithNoMeasurePostsAndAHeldOneCanBeReleased(): void
    {
        $this->price('71250', '26', '90.00');
        $this->price('76706', '26', '60.00');
        [$commercial, $young] = $this->stage([
            $this->row(['chg_cpt' => '71250', 'pat_dob' => '03/25/1964']),
            $this->row(['chg_cpt' => '76706', 'pat_dob' => '03/25/1994', 'pat_mrn' => $this->mrn . 'Y', 'encounter_num' => 'GH-Y' . $this->token, 'chg_accession' => 'Y' . $this->token]),
        ]);
        $result = $this->post();
        $this->assertSame(1, $result->posted, 'the 71250 line gets 364 (age) but not 405/406 (not Medicare); 76706 under 50 gets nothing');
        $this->assertGreaterThanOrEqual(1, $result->measures);
        $this->assertSame(['held', 'posted'], [$this->line($commercial)['status'], $this->line($young)['status']]);
        $measureId = self::int(QueryUtils::fetchSingleValue('SELECT `id` FROM `gifford_measure` WHERE `line_id` = ?', 'id', [$commercial]));
        $this->assertSame('364', self::text(QueryUtils::fetchSingleValue('SELECT `measures` FROM `gifford_measure` WHERE `id` = ?', 'measures', [$measureId])));

        $repository = new MeasureRepository();
        $this->assertTrue($repository->release($measureId, 7, new \DateTimeImmutable(self::NOW)));
        $this->assertFalse($repository->release($measureId, 7, new \DateTimeImmutable(self::NOW)));
        $this->assertSame(1, $this->post()->posted);
        $line = $this->line($commercial);
        $this->assertSame('posted', $line['status']);
        $this->assertSame('released', self::text(QueryUtils::fetchSingleValue('SELECT `status` FROM `gifford_measure` WHERE `id` = ?', 'status', [$measureId])));
        $this->assertCount(0, QueryUtils::fetchRecords("SELECT 1 FROM `billing` WHERE `encounter` = ? AND `code_type` = 'HCPCS'", [$line['encounter']]));
        $this->assertSame([], array_filter($repository->acrRows(new \DateTimeImmutable('2026-08-01'), new \DateTimeImmutable('2026-08-31')), fn ($r): bool => $r->patientId === $this->mrn), 'released: nothing for the registry');
    }

    /**
     * @return array<string, string>
     */
    private static function guarantorAndEmployer(): array
    {
        return [
            'guar_last' => 'Parent',
            'guar_first' => 'Pat',
            'guar_addr1' => '9 Elm St',
            'guar_city' => 'Barre',
            'guar_state' => 'VT',
            'guar_zip' => '05641',
            'emp_name' => 'Target',
            'emp_addr1' => '1 Store Rd',
            'emp_city' => 'Berlin',
            'emp_state' => 'VT',
            'emp_zip' => '05602',
        ];
    }

    public function testAStagedLineWaitsForItsDiagnosesBeforeAnyPostingRun(): void
    {
        [$first] = $this->diagnosisCodes(1);
        $dx = new DxRepository();
        $now = new \DateTimeImmutable(self::NOW);
        $accession = 'A' . $this->token;
        // A site that stages without posting: the line is never held for its diagnoses.
        [$lineId] = $this->stage([$this->row(['chg_clinical' => 'Cough', 'report_text' => 'FINDINGS: clear.', 'report_status' => 'Signed', 'report_signed' => '08/21/2026 09:15'])]);
        $waits = static fn (): array => array_values(array_filter($dx->pending(), static fn ($p): bool => $p->accession === $accession));
        $before = $dx->pendingCount();

        $this->assertSame('staged', $this->line($lineId)['status']);
        $this->assertCount(1, $waits());
        $this->assertSame([], $waits()[0]->otherProblems);

        // A suggestion a coder must look at keeps it waiting; the coder's codes end the wait.
        $this->assertTrue($dx->saveSuggestion($accession, [['code' => $first, 'confidence' => 'medium', 'rationale' => '']], DxDecision::coder(['first code is not high confidence']), 'run-1', $now));
        $this->assertSame([true], array_map(static fn ($p): bool => $p->hasSuggestion, $waits()));
        $this->assertSame($before, $dx->pendingCount());
        $this->assertSame([], $dx->confirm($accession, $first, 1, $now));
        $this->assertSame([], $waits());
        $this->assertSame($before - 1, $dx->pendingCount());
        $this->assertSame('staged', $this->line($lineId)['status']);
    }

    public function testCodingFromTheReportHoldsALineUntilACoderConfirmsItsDiagnoses(): void
    {
        [$first, $second, $third] = $this->diagnosisCodes(3);
        $dx = new DxRepository();
        $now = new \DateTimeImmutable(self::NOW);
        $accession = 'A' . $this->token;
        // Gifford sent no diagnosis: no longer a problem of the row.
        [$lineId] = $this->stage([$this->row(['enc_dx_codes' => '', 'chg_clinical' => 'Cough', 'report_text' => 'FINDINGS: clear.', 'report_status' => 'Signed', 'report_signed' => '08/21/2026 09:15'])]);

        $result = $this->post(dx: $dx);

        $this->assertGreaterThanOrEqual(1, $result->diagnoses);
        $this->assertSame(['held', [DxRepository::PROBLEM]], [$this->line($lineId)['status'], $this->problems($lineId)]);
        $waiting = array_values(array_filter($dx->pending(), static fn ($p): bool => $p->accession === $accession));
        $this->assertCount(1, $waiting);
        $this->assertSame(
            ['Testpatient, Ann', [$this->code], 'Cough', [], false, 'FINDINGS: clear.'],
            [$waiting[0]->patientName, $waiting[0]->charges, $waiting[0]->indication, $waiting[0]->gifford, $waiting[0]->hasSuggestion, $waiting[0]->report?->text]
        );

        // A suggestion with a reason to look waits; the coder sees it with the code set's text.
        $suggested = [
            ['code' => $first, 'confidence' => 'high', 'rationale' => 'The finding.'],
            ['code' => $second, 'confidence' => 'medium', 'rationale' => ''],
        ];
        $this->assertTrue($dx->saveSuggestion($accession, $suggested, DxDecision::coder(['Gifford sent no diagnosis']), 'run-1', $now));
        $this->assertNull($dx->codesFor($accession));
        $waiting = array_values(array_filter($dx->pending(), static fn ($p): bool => $p->accession === $accession));
        $this->assertSame(
            [$first . ' ' . $second, 'Test diagnosis 0', ['Gifford sent no diagnosis'], true],
            [$waiting[0]->suggestedCodes(), $waiting[0]->suggested[0]['text'], $waiting[0]->reasons, $waiting[0]->hasSuggestion]
        );

        // Codes that are not codes, not in the code set, or too many are refused.
        $this->assertSame(['enter at least one code'], $dx->confirm($accession, ' ', 7, $now));
        $this->assertSame(['71046 is not an ICD-10 code', 'not valid for coding: Q99.9Z'], $dx->confirm($accession, '71046 Q999Z', 7, $now));
        $this->assertSame(
            ['a charge takes 2 diagnoses at most', 'not valid for coding: Q99.9Y, Q99.9Z'],
            $dx->confirm($accession, "$first $second $third Q999Y Q999Z", 7, $now)
        );
        $this->assertNull($dx->codesFor($accession));

        // Three valid codes are one too many.
        $this->assertSame(['a charge takes 2 diagnoses at most'], $dx->confirm($accession, "$first $second $third", 7, $now));
        $this->assertNull($dx->codesFor($accession));

        // The coder changes the order: without dots, with a comma, in lower case.
        $this->assertSame([], $dx->confirm($accession, str_replace('.', '', $second) . ', ' . strtolower($first), 7, $now));
        $this->assertSame([$second, $first], $dx->codesFor($accession));
        // Confirmed, the read leaves the page at once though its line stays held until the next
        // run: listed again, it showed the suggestion and looked as if the save were lost.
        $this->assertSame('held', $this->line($lineId)['status']);
        $this->assertSame([], array_values(array_filter($dx->pending(), static fn ($p): bool => $p->accession === $accession)));
        // A later suggestion doesn't undo the coder.
        $this->assertFalse($dx->saveSuggestion($accession, $suggested, DxDecision::suggestion([$first, $second]), 'run-2', $now));

        $this->post(dx: $dx);

        $this->assertSame('posted', $this->line($lineId)['status']);
        $justify = "ICD10|$second:ICD10|$first:";
        $this->assertSame(
            [['ICD10', $second, ''], ['ICD10', $first, ''], ['CPT4', $this->code, $justify]],
            $this->billed($lineId)
        );
        $this->assertSame([], array_filter($dx->pending(), static fn ($p): bool => $p->accession === $accession));
    }

    public function testAnAgreedSuggestionPostsWithItsOwnCodesNotTheVisits(): void
    {
        [$first, $second] = $this->diagnosisCodes(2);
        $dx = new DxRepository();
        $now = new \DateTimeImmutable(self::NOW);
        // Two accessions on one visit; Gifford sent the visit's diagnoses on both.
        [$one, $two] = $this->stage([
            $this->row(['enc_dx_codes' => "$second,$first"]),
            $this->row(['enc_dx_codes' => "$second,$first", 'chg_cpt' => $this->bareCode, 'chg_accession' => 'B' . $this->token]),
        ]);
        $this->assertSame(
            ['gifford' => [$second, $first], 'cpts' => [$this->code], 'payer' => $this->payer, 'location' => 'GHC.TEST'],
            $dx->staged('A' . $this->token)
        );
        $this->assertNull($dx->staged('Z' . $this->token));
        $this->assertSame(['Q99.9Z'], $dx->invalidCodes([$first, 'Q99.9Z']));
        $before = $dx->tally();

        // No reason for a coder: agreed, but the first accession waits for the other's codes.
        $this->assertTrue($dx->saveSuggestion('A' . $this->token, [['code' => $first, 'confidence' => 'high', 'rationale' => '']], DxDecision::suggestion([$first]), 'run-1', $now));
        $this->post(dx: $dx);

        $this->assertSame(['held', 'held'], [$this->line($one)['status'], $this->line($two)['status']]);
        $this->assertWaitsForItsVisit($one, 1);

        // No suggestion for the second accession: it posts with Gifford's code, and the encounter gains it.
        $this->assertTrue($dx->saveSuggestion('B' . $this->token, [], DxDecision::gifford([$second]), 'run-1', $now));
        $this->post(dx: $dx);
        $this->assertSame(1, $dx->tally()['gifford'] - $before['gifford']);
        // A coder can still confirm it afterwards.
        $this->assertSame([], $dx->confirm('B' . $this->token, $second, 7, $now));

        $this->assertSame(
            [['ICD10', $first, ''], ['CPT4', $this->code, "ICD10|$first:"], ['ICD10', $second, ''], ['CPT4', $this->bareCode, "ICD10|$second:"]],
            $this->billed($two)
        );
        $after = $dx->tally();
        $this->assertSame(
            [1, 0, 1, 1],
            [$after['agreed'] - $before['agreed'], $after['gifford'] - $before['gifford'], $after['confirmed'] - $before['confirmed'], $after['no_suggestion'] - $before['no_suggestion']]
        );
    }

    public function testAScreeningMammogramIsCodedFromTheExamWithNoReadAndNoCoder(): void
    {
        [$family, $knee] = $this->diagnosisCodes(2);
        $this->validCode(DxRule::SCREENING_MAMMOGRAM);
        $this->price('77067', '26', '60.00');
        $this->price('77063', '26', '30.00');
        $dx = new DxRepository();
        $now = new \DateTimeImmutable(self::NOW);
        // The screening and its 3-D add-on on one accession, with a family history from
        // Gifford; one sent with no diagnosis at all; and two other exams the same day.
        [$screen, $tomo, $bare, $other, $third] = $this->stage([
            $this->row(['chg_cpt' => '77067', 'enc_dx_codes' => DxRule::SCREENING_MAMMOGRAM . ",$family,$knee"]),
            $this->row(['chg_cpt' => '77063', 'enc_dx_codes' => DxRule::SCREENING_MAMMOGRAM . ",$family,$knee"]),
            $this->row(['chg_cpt' => '77067', 'enc_dx_codes' => '', 'pat_mrn' => $this->mrn . 'B', 'encounter_num' => 'GH-B' . $this->token, 'chg_accession' => 'D' . $this->token]),
            // On a visit of their own: on the screening's, it would wait for their coder.
            $this->row(['chg_accession' => 'B' . $this->token, 'encounter_num' => 'GH-O' . $this->token]),
            $this->row(['chg_cpt' => $this->bareCode, 'chg_accession' => 'C' . $this->token, 'encounter_num' => 'GH-O' . $this->token]),
        ]);
        $before = $dx->tally();
        $waiting = fn (): array => array_values(array_filter($dx->pending(), fn ($p): bool => str_ends_with($p->accession, $this->token)));

        // Before any posting run, as the diagnoses page does on a site that only stages.
        $this->assertGreaterThanOrEqual(2, $dx->settleByExam($now));
        $this->assertSame([DxRule::SCREENING_MAMMOGRAM, $family], $dx->codesFor('A' . $this->token));
        $this->assertSame([DxRule::SCREENING_MAMMOGRAM], $dx->codesFor('D' . $this->token));
        $this->assertNull($dx->codesFor('B' . $this->token));
        $this->assertSame(['B' . $this->token, 'C' . $this->token], array_map(static fn ($p): string => $p->accession, $waiting()));
        $this->assertSame(2, $dx->tally()['exam'] - $before['exam']);

        $this->post(dx: $dx);

        $this->assertSame(
            ['posted', 'posted', 'posted', 'held', 'held'],
            array_map(fn (int $id): string => self::text($this->line($id)['status']), [$screen, $tomo, $bare, $other, $third])
        );
        $mammogram = DxRule::SCREENING_MAMMOGRAM;
        $this->assertSame(
            [['ICD10', $mammogram, ''], ['ICD10', $family, ''], ['CPT4', '77067', "ICD10|$mammogram:ICD10|$family:"], ['CPT4', '77063', "ICD10|$mammogram:ICD10|$family:"]],
            $this->billed($screen)
        );
        $this->assertSame([['ICD10', $mammogram, ''], ['CPT4', '77067', "ICD10|$mammogram:"]], $this->billed($bare));

        // The screening code is never offered for another exam; a coder's codes are.
        $this->assertSame([[], []], array_map(static fn ($p): array => $p->sameDay, $waiting()));
        $this->assertSame([], $dx->confirm('B' . $this->token, "$knee $family", 7, $now));
        // B leaves the page at once, though its line stays held until the next posting run; the
        // same-day read C is offered B's codes.
        $this->assertSame(
            ['C' . $this->token => [['charges' => $this->code, 'codes' => "$knee $family"]]],
            array_column(array_map(static fn ($p): array => ['a' => $p->accession, 's' => $p->sameDay], $waiting()), 's', 'a')
        );
        // A second run settles nothing new and leaves the coder's accession alone.
        $dx->settleByExam($now);
        $this->assertSame([$knee, $family], $dx->codesFor('B' . $this->token));
    }

    public function testAScreeningCallBackIsCodedFromTheExamWhenTheScreeningWasIncomplete(): void
    {
        [$lump, $pain] = $this->diagnosisCodes(2);
        $this->validCode(DxRule::SCREENING_MAMMOGRAM);
        $this->validCode(DxRule::CALL_BACK);
        foreach (['77067', '77065', '76642'] as $code) {
            $this->price($code, '26', '60.00');
        }
        $dx = new DxRepository();
        $now = new \DateTimeImmutable(self::NOW);
        $accession = fn (string $letter): string => $letter . $this->token;
        $read = static fn (string $text): array => ['report_text' => $text, 'report_status' => 'Signed', 'report_signed' => '08/21/2026 09:15'];
        $benign = $read('IMPRESSION: BI-RADS 2 benign.');
        // A later exam of the patient's, on its own visit and accession.
        $later = fn (string $letter, string $day): array => [
            'chg_dos' => $day, 'enc_admit_date' => $day, 'encounter_num' => "GH-$letter" . $this->token, 'chg_accession' => $accession($letter),
        ];
        $other = ['pat_mrn' => $this->mrn . 'N'];
        [$screen, $mammogram, $ultrasound, $kept, $sameDay, $negative, $late, $views] = $this->stage([
            // Read as incomplete: the left diagnostic mammogram twelve days on is its call
            // back, and so are the ultrasounds after that.
            $this->row(['chg_cpt' => '77067', 'enc_dx_codes' => DxRule::SCREENING_MAMMOGRAM]
                + $read('Breast density: BI-RADS density category B.\\nIMPRESSION: BI-RADS Category 0: additional imaging needed.')),
            $this->row(['chg_cpt' => '77065', 'chg_mod1' => 'LT', 'enc_dx_codes' => DxRule::SCREENING_MAMMOGRAM . ",$lump"] + $later('B', '09/01/2026') + $benign),
            $this->row(['chg_cpt' => '76642', 'chg_mod1' => 'LT', 'enc_dx_codes' => ''] + $later('C', '09/02/2026') + $benign),
            // A call back a coder has already coded keeps the coder's codes.
            $this->row(['chg_cpt' => '76642', 'chg_mod1' => 'RT', 'enc_dx_codes' => $pain] + $later('D', '09/03/2026') + $benign),
            // Another exam on the day of the mammogram waits for a coder (on a visit of its
            // own: on the mammogram's, the mammogram would wait with it).
            $this->row(['chg_accession' => $accession('G'), 'encounter_num' => 'GH-G' . $this->token] + $later('B', '09/01/2026')),
            // Another patient's screening was negative: her diagnostic mammogram is no call back.
            $this->row(['chg_cpt' => '77067', 'enc_dx_codes' => DxRule::SCREENING_MAMMOGRAM, 'encounter_num' => 'GH-E' . $this->token, 'chg_accession' => $accession('E')]
                + $other + $read('IMPRESSION: Negative. BI-RADS Category 1.')),
            $this->row(['chg_cpt' => '77065', 'chg_mod1' => 'RT', 'enc_dx_codes' => $lump] + $other + $later('F', '09/01/2026') + $benign),
            // Additional views charged under the screening code, one side: a call back too.
            $this->row(['chg_cpt' => '77067', 'chg_mod1' => '52', 'enc_dx_codes' => DxRule::SCREENING_MAMMOGRAM] + $later('H', '09/04/2026') + $benign),
        ]);
        $before = $dx->tally();
        // The report read the mammogram's own finding and nothing held it back: agreed.
        $suggested = [['code' => $lump, 'confidence' => 'high', 'rationale' => 'a lump']];
        $this->assertTrue($dx->saveSuggestion($accession('B'), $suggested, DxDecision::suggestion([$lump]), 'run-1', $now));
        $this->assertSame([], $dx->confirm($accession('D'), $pain, 7, $now));

        $this->assertTrue($dx->followsIncompleteScreening($accession('B'), ['77065']));
        $this->assertTrue($dx->followsIncompleteScreening($accession('C'), ['76642']));
        $this->assertFalse($dx->followsIncompleteScreening($accession('F'), ['77065']));
        $this->assertTrue($dx->followsIncompleteScreening($accession('H'), ['77067']));
        // Not the screening itself, not another kind of exam, not an accession no file has.
        $this->assertFalse($dx->followsIncompleteScreening($accession('A'), ['77067']));
        $this->assertFalse($dx->followsIncompleteScreening($accession('B'), ['77065', $this->code]));
        $this->assertFalse($dx->followsIncompleteScreening($accession('Z'), ['77065']));

        $dx->settleByExam($now);

        $this->assertSame([DxRule::SCREENING_MAMMOGRAM], $dx->codesFor($accession('A')));
        // R92.8 first, then Gifford's first other code; the screening code never follows.
        $this->assertSame([DxRule::CALL_BACK, $lump], $dx->codesFor($accession('B')));
        $this->assertSame([DxRule::CALL_BACK], $dx->codesFor($accession('C')));
        $this->assertSame([$pain], $dx->codesFor($accession('D')));
        $this->assertNull($dx->codesFor($accession('F')));
        $this->assertSame([DxRule::CALL_BACK], $dx->codesFor($accession('H')));
        $after = $dx->tally();
        $this->assertSame(
            [3, 0, 2, 1],
            [
                $after['call_back'] - $before['call_back'], $after['agreed'] - $before['agreed'], $after['exam'] - $before['exam'],
                $after['confirmed'] - $before['confirmed'],
            ]
        );
        // What the report gave is still kept beside the codes.
        $this->assertSame(
            json_encode($suggested),
            QueryUtils::fetchSingleValue('SELECT `suggested_json` FROM `gifford_dx` WHERE `accession` = ?', 'suggested_json', [$accession('B')])
        );
        // A second pass changes nothing.
        $dx->settleByExam($now);
        $this->assertSame($after, $dx->tally());

        $this->post(dx: $dx);

        $this->assertSame(
            ['posted', 'posted', 'posted', 'posted', 'held', 'posted', 'held'],
            array_map(fn (int $id): string => self::text($this->line($id)['status']), [$screen, $mammogram, $ultrasound, $kept, $sameDay, $negative, $late])
        );
        $callBack = DxRule::CALL_BACK;
        // The procedure code and the side are as Gifford sent them.
        $this->assertSame([['ICD10', $callBack, ''], ['ICD10', $lump, ''], ['CPT4', '77065', "ICD10|$callBack:ICD10|$lump:"]], $this->billed($mammogram));
        $this->assertStringContainsString('LT', $this->billedModifier($mammogram));
        $this->assertSame([['ICD10', $callBack, ''], ['CPT4', '76642', "ICD10|$callBack:"]], $this->billed($ultrasound));
        // So is the modifier: the one-sided additional views keep the screening code and 52.
        $this->assertSame('posted', self::text($this->line($views)['status']));
        $this->assertSame([['ICD10', $callBack, ''], ['CPT4', '77067', "ICD10|$callBack:"]], $this->billed($views));
        $this->assertStringContainsString('52', $this->billedModifier($views));
        // The call back's code is not offered for the other exam of that day.
        $waiting = array_values(array_filter($dx->pending(), fn ($p): bool => $p->accession === $accession('G')));
        $this->assertSame([[]], array_map(static fn ($p): array => $p->sameDay, $waiting));
    }

    public function testWithoutCodingFromTheReportALineWithNoDiagnosisIsStillHeld(): void
    {
        [$lineId] = $this->stage([$this->row(['enc_dx_codes' => ''])]);

        $this->post();

        $this->assertSame(['held', [ChargeRowParser::NO_DIAGNOSES]], [$this->line($lineId)['status'], $this->problems($lineId)]);
    }

    public function testAChargePostsWithTheCodeAPersonChangedItToAndItsResendIsADuplicate(): void
    {
        $review = new ReviewRepository(new ChargeRowParser(), new PayerMap());
        $now = new \DateTimeImmutable(self::NOW);
        $accession = 'A' . $this->token;
        [$line] = $this->stage([$this->row()]);

        $this->assertSame(['ZZ9ZZ is not an active CPT4 code on this site'], $review->changeCode($accession, $this->code, 'ZZ9ZZ', $now));
        $this->assertSame(['accession ' . $accession . ' has no ' . $this->bareCode . ' charge waiting to post'], $review->changeCode($accession, $this->bareCode, $this->code, $now));
        $this->assertSame(['the charge already has that code'], $review->changeCode($accession, $this->code, $this->code, $now));
        $this->assertCount(1, $review->changeCode($accession, $this->code, 'nope', $now));
        $this->assertSame('', $this->line($line)['changed_code'], 'a refused change leaves the line alone');

        // Changed, changed back (which undoes it), and changed again.
        $this->assertSame([], $review->changeCode($accession, $this->code, strtolower($this->bareCode), $now));
        $this->assertSame([$this->bareCode, $this->bareCode], [$this->line($line)['code'], $this->line($line)['changed_code']]);
        $this->assertSame([], $review->changeCode($accession, $this->bareCode, $this->code, $now));
        $this->assertSame([$this->code, ''], [$this->line($line)['code'], $this->line($line)['changed_code']]);
        $this->assertSame([], $review->changeCode($accession, $this->code, $this->bareCode, $now));
        $this->assertStringContainsString('"chg_cpt":"' . $this->code . '"', self::text($this->line($line)['raw_json']), 'the row keeps the code Gifford sent');

        $this->assertSame(1, $this->post()->posted);
        $this->assertContains(['CPT4', $this->bareCode, 'ICD10|I50.20:ICD10|Z95.811:'], $this->billed($line));
        $this->assertSame('80.00', self::text(QueryUtils::fetchSingleValue('SELECT `fee` FROM `billing` WHERE `id` = ?', 'fee', [$this->line($line)['billing_id']])));
        $this->assertSame(['accession ' . $accession . ' has no ' . $this->bareCode . ' charge waiting to post'], $review->changeCode($accession, $this->bareCode, $this->code, $now), 'a posted charge is changed on the fee sheet');

        // Gifford sends it again, as it was and corrected: both are the charge already posted.
        [$asSent, $corrected] = $this->stage([$this->row(), $this->row(['chg_cpt' => $this->bareCode])]);
        $result = $this->post();
        $this->assertSame([0, 2], [$result->posted, $result->duplicates]);
        $this->assertSame(['duplicate', 'duplicate'], [$this->line($asSent)['status'], $this->line($corrected)['status']]);
    }

    public function testACodeOnTheHoldListIsHeldUntilItIsTakenOffAndTheVisitsOtherLineWaitsWithIt(): void
    {
        [$onHold, $other] = $this->stage([$this->row(), $this->row(['chg_cpt' => $this->bareCode])]);
        $list = 'ZZ9ZZ, ' . strtolower($this->code);

        $this->post(holdCodes: $list);
        $this->assertSame(['held', 'held'], [$this->line($onHold)['status'], $this->line($other)['status']]);
        $this->assertWaitsForItsVisit($other, 1);
        $this->assertSame([HoldCodes::problem('CPT4', $this->code)], $this->problems($onHold));
        $review = new ReviewRepository(new ChargeRowParser(), new PayerMap());
        $held = array_values(array_filter($review->heldLines(), static fn (HeldLine $l): bool => $l->id === $onHold));
        $this->assertCount(1, $held);
        $this->assertTrue($held[0]->onHold);

        // A person cannot post it anyway: only the list lets it go.
        QueryUtils::sqlStatementThrowException('UPDATE `gifford_charge_line` SET `released` = 1 WHERE `id` = ?', [$onHold]);
        $this->post(holdCodes: $list);
        $this->assertSame(['held', 'held'], [$this->line($onHold)['status'], $this->line($other)['status']]);

        // Off the list, it posts on the next run with the line that waited, on one encounter.
        $this->post(holdCodes: 'ZZ9ZZ');
        $this->assertSame(['posted', 'posted'], [$this->line($onHold)['status'], $this->line($other)['status']]);
        $this->assertSame($this->line($other)['encounter'], $this->line($onHold)['encounter']);
    }

    public function testAVisitPostsWholeOnceItsHeldLinesClearOrAreSkipped(): void
    {
        $this->price('73030', '26', '25.00');
        [$skipped, $cleared, $waiting] = $this->stage([
            $this->row(),
            $this->row(['chg_cpt' => $this->bareCode, 'chg_accession' => 'B' . $this->token]),
            $this->row(['chg_cpt' => '73030', 'chg_accession' => 'C' . $this->token]),
        ]);
        $both = $this->code . ', ' . $this->bareCode;

        $this->assertSame(0, $this->post(holdCodes: $both)->posted);
        $this->assertWaitsForItsVisit($waiting, 2);
        $this->assertStringContainsString('2 other lines of this visit are held; this one posts with them', $this->problems($waiting)[0]);

        // A skipped line no longer holds the visit; the one still held does.
        $now = new \DateTimeImmutable(self::NOW);
        $this->assertTrue((new ReviewRepository(new ChargeRowParser(), new PayerMap()))->skip($skipped, $now));
        $this->assertSame(0, $this->post(holdCodes: $both)->posted);
        $this->assertWaitsForItsVisit($waiting, 1);

        // Off the list, the held line posts with the one that waited, on one encounter.
        $this->assertSame(2, $this->post(holdCodes: $this->code)->posted);
        $this->assertSame(['skipped', 'posted', 'posted'], [$this->line($skipped)['status'], $this->line($cleared)['status'], $this->line($waiting)['status']]);
        $this->assertSame($this->line($cleared)['encounter'], $this->line($waiting)['encounter']);
    }

    public function testAWaitingLineAPersonReleasesPostsWithoutTheHeldOne(): void
    {
        [$onHold, $waiting] = $this->stage([$this->row(), $this->row(['chg_cpt' => $this->bareCode, 'chg_accession' => 'B' . $this->token])]);
        $this->post(holdCodes: $this->code);
        $this->assertWaitsForItsVisit($waiting, 1);

        $this->assertTrue((new ReviewRepository(new ChargeRowParser(), new PayerMap()))->release($waiting, new \DateTimeImmutable(self::NOW)));
        $this->assertSame(1, $this->post(holdCodes: $this->code)->posted);
        $this->assertSame(['held', 'posted'], [$this->line($onHold)['status'], $this->line($waiting)['status']]);
    }

    public function testARowHeldBeforeItIsReadDoesNotHoldItsVisit(): void
    {
        // A reversal comes with units -1: it never posts, and the visit's charge does.
        [$charge, $reversal] = $this->stage([
            $this->row(),
            $this->row(['chg_cpt' => $this->bareCode, 'chg_units' => '-1', 'chg_accession' => 'B' . $this->token]),
        ]);

        $this->assertSame(1, $this->post()->posted);
        $this->assertSame(['posted', 'held'], [$this->line($charge)['status'], $this->line($reversal)['status']]);
        $this->assertStringNotContainsString(ChargePoster::VISIT_PREFIX, implode("\n", $this->problems($reversal)));
    }

    public function testAReversalOfAChargeNotPostedYetSettlesBothAndTheVisitsOtherChargePosts(): void
    {
        [$other, $charge, $reversal] = $this->stage([
            $this->row(['chg_cpt' => $this->bareCode, 'chg_accession' => 'B' . $this->token, 'chg_unique_id' => 'B1' . $this->token]),
            $this->row(['chg_unique_id' => 'A1' . $this->token]),
            $this->reversalRow('A1' . $this->token),
        ]);

        $result = $this->post();
        $this->assertSame([1, 1], [$result->posted, $result->reversals]);
        $this->assertSame(['posted', 'reversed', 'reversal'], $this->statuses($other, $charge, $reversal));
        $codes = array_column($this->billed($other), 1);
        $this->assertContains($this->bareCode, $codes);
        $this->assertNotContains($this->code, $codes);
    }

    public function testAReversalOfAnUnbilledChargeWaitsUntilAPersonDeletesItFromTheFeeSheet(): void
    {
        [$charge] = $this->stage([$this->row(['chg_unique_id' => 'A1' . $this->token])]);
        $this->assertSame(1, $this->post()->posted);
        [$reversal] = $this->stage([$this->reversalRow('A1' . $this->token)]);

        $this->assertSame(0, $this->post()->reversals);
        $this->assertSame(['posted', 'held'], $this->statuses($charge, $reversal));
        $this->assertStringStartsWith(Corrections::REVERSAL_PREFIX, $this->problems($reversal)[0]);
        $this->assertStringContainsString('not billed yet: delete it from the fee sheet', $this->problems($reversal)[0]);

        QueryUtils::sqlStatementThrowException('UPDATE `billing` SET `activity` = 0 WHERE `id` = ?', [$this->line($charge)['billing_id']]);
        $this->assertSame(1, $this->post()->reversals);
        $this->assertSame(['reversed', 'reversal'], $this->statuses($charge, $reversal));
    }

    public function testAReversalOfABilledChargeNamesThePayerAndHowToCorrectTheClaim(): void
    {
        [$charge] = $this->stage([$this->row(['chg_unique_id' => 'A1' . $this->token])]);
        $this->assertSame(1, $this->post()->posted);
        $this->bill($charge, 'ICN' . $this->token);
        // Reversed and sent again on another visit: not a duplicate of the billed one.
        [$reversal, $again] = $this->stage([
            $this->reversalRow('A1' . $this->token),
            $this->row(['chg_unique_id' => 'A2' . $this->token, 'encounter_num' => 'GH2-' . $this->token]),
        ]);

        $this->post();
        $this->assertSame(['posted', 'held', 'held'], $this->statuses($charge, $reversal, $again));
        $problem = $this->problems($reversal)[0];
        $this->assertStringContainsString('billed 2026-09-01 to Payer ' . $this->token, $problem);
        $this->assertStringContainsString('replacement claim', $problem);
        $this->assertStringContainsString('payer claim number ICN' . $this->token, $problem);
        $this->assertStringContainsString('reversal (line id ' . $reversal . ') waits for a person', implode("\n", $this->problems($again)));

        QueryUtils::sqlStatementThrowException('UPDATE `insurance_companies` SET `ins_type_code` = 2 WHERE `id` = ?', [$this->companyId]);
        $this->post();
        $this->assertStringContainsString('clerical reopening', $this->problems($reversal)[0]);
        QueryUtils::sqlStatementThrowException('UPDATE `insurance_companies` SET `ins_type_code` = 17 WHERE `id` = ?', [$this->companyId]);

        // The claim corrected and the line off the fee sheet: the reversal clears, the charge sent again posts.
        QueryUtils::sqlStatementThrowException('UPDATE `billing` SET `activity` = 0 WHERE `id` = ?', [$this->line($charge)['billing_id']]);
        $result = $this->post();
        $this->assertSame([1, 1], [$result->reversals, $result->posted]);
        $this->assertSame(['reversed', 'reversal', 'posted'], $this->statuses($charge, $reversal, $again));
    }

    public function testAReversalWithNoChargeToMatchOrOfPartOfTheUnitsIsHeld(): void
    {
        [$unknown, $noOid, $charge, $part] = $this->stage([
            $this->reversalRow('NONE' . $this->token),
            $this->reversalRow(''),
            $this->row(['chg_unique_id' => 'A1' . $this->token, 'chg_units' => '2']),
            $this->reversalRow('A1' . $this->token),
        ]);

        $this->post();
        $this->assertSame(['held', 'held', 'posted', 'held'], $this->statuses($unknown, $noOid, $charge, $part));
        $this->assertStringContainsString('has not come from Gifford', $this->problems($unknown)[0]);
        $this->assertStringContainsString('sent no original_oid', $this->problems($noOid)[0]);
        $this->assertStringContainsString('reverses 1 of the 2 units', $this->problems($part)[0]);
    }

    public function testAnAddendumIsDoneUnlessItsChargeIsBilledAndWaitsForItsCharge(): void
    {
        [$charge] = $this->stage([$this->row(['chg_unique_id' => 'A1' . $this->token])]);
        $this->assertSame(1, $this->post()->posted);
        [$early, $orphan] = $this->stage([$this->addendumRow('A' . $this->token), $this->addendumRow('Z' . $this->token)]);

        $result = $this->post();
        $this->assertSame([1, 0], [$result->addenda, $result->posted]);
        $this->assertSame(['addendum', 'held'], $this->statuses($early, $orphan));
        $this->assertStringStartsWith(Corrections::ADDENDUM_PREFIX, $this->problems($orphan)[0]);
        $this->assertStringContainsString('no charge on accession Z' . $this->token, $this->problems($orphan)[0]);

        $this->bill($charge, '');
        [$late] = $this->stage([$this->addendumRow('A' . $this->token)]);
        $this->post();
        $this->assertSame('held', $this->line($late)['status']);
        $this->assertStringContainsString('was billed 2026-09-01 to Payer ' . $this->token, $this->problems($late)[0]);
        $this->assertStringContainsString('none on file yet', $this->problems($late)[0]);
    }

    /**
     * @return array<string, string>
     */
    private function reversalRow(string $originalOid): array
    {
        return $this->row(['action_type' => 'REVERSAL', 'original_oid' => $originalOid, 'chg_units' => '-1', 'chg_unique_id' => 'R' . bin2hex(random_bytes(3)) . '~']);
    }

    /**
     * @return array<string, string>
     */
    private function addendumRow(string $accession): array
    {
        return $this->row([
            'action_type' => 'ADDENDUM',
            'chg_accession' => $accession,
            'chg_units' => '0',
            'report_status' => 'Addendum',
            'chg_unique_id' => 'D' . bin2hex(random_bytes(3)),
        ]);
    }

    /**
     * Mark a posted line's charge billed 2026-09-01 on a claim to the test payer, with its 835 claim number when one is given.
     */
    private function bill(int $lineId, string $claimNumber): void
    {
        $line = $this->line($lineId);
        QueryUtils::sqlStatementThrowException("UPDATE `billing` SET `billed` = 1, `bill_date` = '2026-09-01 10:00:00' WHERE `id` = ?", [$line['billing_id']]);
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `claims` (`patient_id`, `encounter_id`, `version`, `payer_id`, `status`, `payer_type`, `bill_time`) VALUES (?, ?, 1, ?, 2, 1, '2026-09-01 10:00:00')",
            [$line['pid'], $line['encounter'], $this->companyId]
        );
        if ($claimNumber !== '') {
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO `ar_activity` (`pid`, `encounter`, `sequence_no`, `code`, `payer_type`, `post_time`, `post_user`, `session_id`, `modified_time`, `follow_up`, `account_code`, `payer_claim_number`)"
                . " VALUES (?, ?, 1, '', 1, '2026-09-15 10:00:00', 1, 0, '2026-09-15 10:00:00', '', '', ?)",
                [$line['pid'], $line['encounter'], $claimNumber]
            );
        }
    }

    /**
     * @return list<string>
     */
    private function statuses(int ...$lineIds): array
    {
        return array_map(fn (int $id): string => self::text($this->line($id)['status']), array_values($lineIds));
    }

    public function testAHeldCodeChangedToOneOffTheListPosts(): void
    {
        [$line] = $this->stage([$this->row()]);
        $this->post(holdCodes: $this->code);
        $this->assertSame('held', $this->line($line)['status']);

        $review = new ReviewRepository(new ChargeRowParser(), new PayerMap());
        $this->assertSame([], $review->changeCode('A' . $this->token, $this->code, $this->bareCode, new \DateTimeImmutable(self::NOW)));
        $this->post(holdCodes: $this->code);
        $this->assertSame('posted', $this->line($line)['status']);
        $this->assertContains(['CPT4', $this->bareCode, 'ICD10|I50.20:ICD10|Z95.811:'], $this->billed($line));
    }

    public function testTheDiagnosesPageNamesTheCodeGiffordSentBesideAChangedOne(): void
    {
        $accession = 'A' . $this->token;
        $this->stage([$this->row(['chg_mod1' => 'LT'])]);
        $dx = new DxRepository();
        $find = static function () use ($dx, $accession): ?PendingDx {
            foreach ($dx->pending() as $item) {
                if ($item->accession === $accession) {
                    return $item;
                }
            }
            return null;
        };
        $before = $find();
        $this->assertNotNull($before);
        $this->assertSame([[$this->code . '-LT'], [$this->code]], [$before->charges, $before->codes]);

        $this->assertSame([], (new ReviewRepository(new ChargeRowParser(), new PayerMap()))->changeCode($accession, $this->code, $this->bareCode, new \DateTimeImmutable(self::NOW)));
        $after = $find();
        $this->assertNotNull($after);
        $this->assertSame([[$this->bareCode . '-LT (sent as ' . $this->code . ')'], [$this->bareCode]], [$after->charges, $after->codes]);
    }

    private function cciEdit(string $column1, string $column2, string $indicator): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `gifford_cci_edit` (`column1`, `column2`, `indicator`) VALUES (?, ?, ?)',
            [$column1, $column2, $indicator]
        );
    }

    private function billedModifier(int $lineId): string
    {
        return self::text(QueryUtils::fetchSingleValue('SELECT `modifier` FROM `billing` WHERE `id` = ?', 'modifier', [$this->line($lineId)['billing_id']]));
    }

    private function repeatProblem(string $otherAccession): string
    {
        return 'repeat procedure? CPT4 ' . $this->code . ' is also on accession ' . $otherAccession . ' for this patient on 2026-08-20;'
            . ' post it with modifier 76 (same physician) or 77 (another physician), or skip it if it is a duplicate';
    }

    /**
     * The real add-ons plus $bareCode needing $code. Posting reads every pending line in
     * the database, so the real rules must stay in force for lines that aren't this test's.
     */
    private function addOns(): AddOnCodes
    {
        return new AddOnCodes(AddOnCodes::PARENTS + [$this->bareCode => [$this->code]]);
    }

    private function post(AddOnCodes $addOns = new AddOnCodes(), ?DxRepository $dx = null, string $holdCodes = ''): PostResult
    {
        $settings = PostSettings::load($this->facilityId, $this->facilityId);
        $this->assertNotNull($settings);

        return $this->poster($addOns, $dx, $holdCodes)->run($settings);
    }

    /**
     * Put a real code in the site's code set (a second row when it is loaded already).
     */
    private function validCode(string $code): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `icd10_dx_order_code` (`dx_code`, `formatted_dx_code`, `valid_for_coding`, `short_desc`, `long_desc`, `active`, `revision`)'
            . " VALUES (?, ?, '1', ?, ?, 1, 1)",
            [str_pad(str_replace('.', '', $code), 7), str_pad($code, 10), 'Test ' . $this->token, 'Test diagnosis ' . $code]
        );
    }

    /**
     * Made-up diagnosis codes in the site's code set, valid for coding.
     *
     * @return list<string> with the dot
     */
    private function diagnosisCodes(int $count): array
    {
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            $code = 'U' . (7 - $i) . $this->token[0] . '.' . substr($this->token, 1, 2);
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO `icd10_dx_order_code` (`dx_code`, `formatted_dx_code`, `valid_for_coding`, `short_desc`, `long_desc`, `active`, `revision`)'
                . " VALUES (?, ?, '1', ?, ?, 1, 1)",
                [str_pad(str_replace('.', '', $code), 7), str_pad($code, 10), 'Test ' . $this->token, 'Test diagnosis ' . $i . "\r\n"]
            );
            $codes[] = $code;
        }

        return $codes;
    }

    /**
     * @return list<list<string>> [code type, code, justify] of the encounter's billing rows, in order
     */
    private function billed(int $lineId): array
    {
        return array_map(
            static fn (array $r): array => array_values(array_map(self::text(...), $r)),
            QueryUtils::fetchRecords('SELECT `code_type`, `code`, `justify` FROM `billing` WHERE `encounter` = ? ORDER BY `id`', [$this->line($lineId)['encounter']])
        );
    }

    private function poster(AddOnCodes $addOns, ?DxRepository $dx = null, string $holdCodes = ''): ChargePoster
    {
        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new \DateTimeImmutable(self::NOW));

        return new ChargePoster(
            new ChargeLineRepository(),
            new ChargeRowParser(),
            new PayerMap(),
            new PriceBook(),
            new SiteWriter(),
            $clock,
            addOns: $addOns,
            dx: $dx,
            holdCodes: HoldCodes::fromSetting($holdCodes),
        );
    }

    /**
     * The test patient's row for another visit, on its own day and accession.
     *
     * @param array<string, string> $more
     * @return array<string, string>
     */
    private function laterVisit(string $letter, string $day, array $more = []): array
    {
        return $this->row([
            'encounter_num' => "GH-$letter" . $this->token,
            'chg_dos' => $day,
            'enc_admit_date' => $day,
            'chg_accession' => $letter . $this->token,
        ] + $more);
    }

    /** The line waits with a "visit held:" problem for the $held other lines of its visit. */
    private function assertWaitsForItsVisit(int $lineId, int $held): void
    {
        $this->assertSame('held', self::text($this->line($lineId)['status']));
        $problems = $this->problems($lineId);
        $this->assertCount(1, $problems);
        $this->assertStringStartsWith(ChargePoster::VISIT_PREFIX . ' ' . $held . ' other line', $problems[0]);
    }

    /**
     * Save the rows as one new batch.
     *
     * @param list<array<string, string>> $rows
     * @return list<int> the lines' ids, in row order
     */
    private function stage(array $rows): array
    {
        $parser = new ChargeRowParser();
        $lines = [];
        foreach ($rows as $i => $values) {
            $raw = new RawRow($i + 2, $values);
            $lines[] = StagedLine::fromRow($raw, $parser->parse($raw));
        }
        $batchId = (new ChargeBatchRepository())->saveStagedBatch('RAD_TEST.xlsx', bin2hex(random_bytes(32)), new \DateTimeImmutable(self::NOW), $lines);
        $this->batchIds[] = $batchId;

        return array_map(
            static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0,
            QueryUtils::fetchTableColumn('SELECT `id` FROM `gifford_charge_line` WHERE `batch_id` = ? ORDER BY `line_number`', 'id', [$batchId])
        );
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function row(array $overrides = []): array
    {
        return array_merge([
            'encounter_num' => 'GH-' . $this->token,
            'pat_mrn' => $this->mrn,
            'pat_last' => 'Testpatient',
            'pat_first' => 'Ann',
            'pat_sex' => 'F',
            'pat_dob' => '03/25/1964',
            'pat_addr1' => '1 Main St',
            'pat_city' => 'Randolph',
            'pat_state' => 'VT',
            'pat_zip' => '05060',
            'enc_admit_date' => '08/20/2026',
            'enc_dx_codes' => 'I50.20,Z95.811',
            'prov_rend_name' => 'Reader, Ray',
            'prov_rend_npi' => $this->renderingNpi,
            'prov_ref_name' => 'Sender, Sue',
            'prov_ref_npi' => $this->referringNpi,
            'chg_dos' => '08/20/2026',
            'chg_cpt' => $this->code,
            'chg_hcpcs' => '',
            'chg_units' => '1',
            'chg_pos' => '50',
            'chg_accession' => 'A' . $this->token,
            'chg_location' => 'GHC.TEST',
            'ins1_rank' => '1',
            'ins1_mnemonic' => $this->payer,
            'ins1_payer_name' => 'TEST PAYER',
            'ins1_member_id' => '38097',
            'ins1_sub_name' => 'Testpatient, Ann',
            'ins1_sub_dob' => '03/25/1964',
            'ins1_sub_gender' => 'F',
            'ins1_relate' => '18',
        ], $overrides);
    }

    /**
     * A brain MRI for a BCBSVT outpatient, on the visit and day given.
     *
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function bcbsvtRow(string $mnemonic, string $visit, string $day, array $overrides = []): array
    {
        return $this->row(array_merge([
            'encounter_num' => 'G' . $visit . '-' . $this->token,
            'enc_admit_date' => $day,
            'chg_dos' => $day,
            'chg_accession' => $visit . $this->token,
            'chg_cpt' => '70553',
            'chg_pos' => '22',
            'ins1_mnemonic' => $mnemonic,
            'ins1_payer_name' => 'BCBS VERMONT',
            'ins1_member_id' => 'ZIE' . $this->token,
        ], $overrides));
    }

    private function price(string $code, string $modifier, string $fee): void
    {
        $ctId = QueryUtils::fetchSingleValue("SELECT `ct_id` FROM `code_types` WHERE `ct_key` = 'CPT4'", 'ct_id');
        $id = QueryUtils::sqlInsert(
            'INSERT INTO `codes` (`code_text`, `code`, `code_type`, `modifier`, `units`, `fee`, `active`) VALUES (?, ?, ?, ?, 1, ?, 1)',
            ['Test study ' . $code, $code, $ctId, $modifier, $fee]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `prices` (`pr_id`, `pr_selector`, `pr_level`, `pr_price`) VALUES (?, '', 'standard', ?)",
            [$id, $fee]
        );
        $this->codeIds[] = $id;
    }

    /**
     * An address a claim can carry, as the poster asks of every payer's company.
     */
    private function giveAddress(int $companyId): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `addresses` (`id`, `line1`, `city`, `state`, `zip`, `foreign_id`) VALUES (?, 'PO BOX 1', 'Randolph', 'VT', '05060', ?)",
            [QueryUtils::generateId(), $companyId]
        );
    }

    /**
     * @return array<mixed>
     */
    private function line(int $id): array
    {
        $row = QueryUtils::querySingleRow('SELECT * FROM `gifford_charge_line` WHERE `id` = ?', [$id]);
        $this->assertIsArray($row);

        return $row;
    }

    /**
     * @return list<string>
     */
    private function problems(int $id): array
    {
        $decoded = json_decode(self::text($this->line($id)['problems_json']), true);
        $this->assertIsArray($decoded);

        return array_values(array_map(self::text(...), $decoded));
    }

    /**
     * @return list<string>
     */
    private static function text2(mixed $row): array
    {
        return is_array($row) ? array_values(array_map(self::text(...), $row)) : [];
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value) => (string) $value,
            default => '',
        };
    }

    private static function root(): string
    {
        return dirname(__DIR__, 5);
    }
}
