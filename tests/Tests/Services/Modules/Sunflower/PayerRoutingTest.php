<?php

/**
 * Sunflower's 2027 payer routing warnings in the Billing Manager.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\Sunflower;

use Cmsvt\OpenEMR\Modules\Sunflower\Billing\PayerRouting;
use Cmsvt\OpenEMR\Modules\Sunflower\Globals\SunflowerGlobals;
use Composer\Autoload\ClassLoader;
use DateTimeImmutable;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Billing\BillingManagerPayerWarningsEvent;
use PHPUnit\Framework\TestCase;

class PayerRoutingTest extends TestCase
{
    /** Made-up ids no real record uses; cleanup removes them. */
    private const PID = 990021;
    private const OPHTHALMOLOGIST = 990031;
    private const OPTOMETRIST = 990032;
    private const OTHER_PROVIDER = 990033;
    private const MEDICAL_PLAN = 990041;
    private const VISION_PLAN = 990042;

    private int $nextEncounter = 990021001;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
        }
        $loader->addPsr4(
            'Cmsvt\\OpenEMR\\Modules\\Sunflower\\',
            dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-sunflower/src/'
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
        foreach ([[self::MEDICAL_PLAN, 'Sunflower Test Medical', '68069'], [self::VISION_PLAN, 'Centene Test Vision', '56190']] as [$id, $name, $payerId]) {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO insurance_companies (id, name, cms_id) VALUES (?, ?, ?)',
                [$id, $name, $payerId]
            );
        }
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    public function testNothingBeforeTheStartDate(): void
    {
        $encounter = $this->visit(self::OPTOMETRIST, ['92014'], ['H52.13']);

        $this->assertSame([[], []], $this->warnings($encounter, '2026-12-31'));
    }

    public function testAnOptometristBilledToTheMedicalPlan(): void
    {
        $encounter = $this->visit(self::OPTOMETRIST, ['92014'], ['H40.1131']);

        $this->assertSame(
            [['Optometry claims go to Centene Test Vision (payer ID 56190).'], []],
            $this->warnings($encounter)
        );
    }

    public function testARoutineVisitBilledToTheMedicalPlan(): void
    {
        $encounter = $this->visit(self::OPHTHALMOLOGIST, ['92014', '92015'], ['H52.13', 'Z01.00']);

        $this->assertSame(
            [['Routine vision goes to Centene Test Vision (payer ID 56190).'], []],
            $this->warnings($encounter)
        );
    }

    public function testAMedicalVisitBilledToTheVisionPlan(): void
    {
        $encounter = $this->visit(self::OPHTHALMOLOGIST, ['92014'], ['H52.13', 'H40.1131']);

        $this->assertSame(
            [[], ['Medical eye care goes to Sunflower Test Medical (payer ID 68069).']],
            $this->warnings($encounter)
        );
    }

    public function testARefractionOnAMedicalClaimToTheMedicalPlan(): void
    {
        $encounter = $this->visit(self::OPHTHALMOLOGIST, ['92014', '92015'], ['H40.1131']);

        [$medical] = $this->warnings($encounter);

        $this->assertSame(['Leave 92015 off a Sunflower Test Medical (payer ID 68069) claim; it can get the claim rejected.'], $medical);
    }

    public function testAProviderNotListedIsNotChecked(): void
    {
        $encounter = $this->visit(self::OTHER_PROVIDER, ['92014'], ['H52.13']);

        $this->assertSame([[], []], $this->warnings($encounter));
    }

    /**
     * @param list<string> $procedures
     * @param list<string> $diagnoses
     */
    private function visit(int $provider, array $procedures, array $diagnoses): int
    {
        $encounter = $this->nextEncounter++;
        QueryUtils::sqlInsert(
            "INSERT INTO form_encounter (date, pid, encounter, provider_id, uuid) VALUES ('2026-12-15 09:00:00', ?, ?, ?, UNHEX(REPLACE(UUID(), '-', '')))",
            [self::PID, $encounter, $provider]
        );
        foreach ([['CPT4', $procedures], ['ICD10', $diagnoses]] as [$type, $codes]) {
            foreach ($codes as $code) {
                QueryUtils::sqlInsert(
                    "INSERT INTO billing (date, code_type, code, pid, encounter, activity) VALUES (NOW(), ?, ?, ?, ?, 1)",
                    [$type, $code, self::PID, $encounter]
                );
            }
        }
        return $encounter;
    }

    /**
     * @return array{list<string>, list<string>} warnings for the medical plan, then the vision plan
     */
    private function warnings(int $encounter, string $today = '2027-01-04'): array
    {
        $event = new BillingManagerPayerWarningsEvent(self::PID, $encounter, [self::MEDICAL_PLAN, self::VISION_PLAN]);
        $globals = new OEGlobalsBag([
            SunflowerGlobals::ROUTING_START_DATE => '2027-01-01',
            SunflowerGlobals::ROUTING_MEDICAL_INSURANCE_IDS => (string) self::MEDICAL_PLAN,
            SunflowerGlobals::ROUTING_VISION_INSURANCE_IDS => (string) self::VISION_PLAN,
            SunflowerGlobals::ROUTING_OPHTHALMOLOGIST_IDS => (string) self::OPHTHALMOLOGIST,
            SunflowerGlobals::ROUTING_OPTOMETRIST_IDS => (string) self::OPTOMETRIST,
            SunflowerGlobals::ROUTING_ROUTINE_PROCEDURE_CODES => '92002, 92004, 92012, 92014, S0620, S0621, 92015',
            SunflowerGlobals::ROUTING_ROUTINE_DIAGNOSIS_CODES => 'Z01.00, Z01.01, Z01.020, Z01.021, Z46.0, Z13.5, H52.0*, H52.1*, H52.20*, H52.21*, H52.22*, H52.31, H52.4, H52.6, H52.7',
            SunflowerGlobals::ROUTING_MEDICAL_LEAVE_OFF_CODES => '92015',
        ]);
        (new PayerRouting($globals, new DateTimeImmutable($today)))->apply($event);
        return [$event->warningsFor(self::MEDICAL_PLAN), $event->warningsFor(self::VISION_PLAN)];
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM billing WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM insurance_companies WHERE id IN (?, ?)', [self::MEDICAL_PLAN, self::VISION_PLAN]);
    }
}
