<?php

/**
 * Database tests for the Gifford claims kept out of the nightly run.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\GiffordCharges;

use Cmsvt\OpenEMR\Modules\Customizations\Billing\Nightly\ClaimHoldsEvent;
use Cmsvt\OpenEMR\Modules\Customizations\Billing\Nightly\NightlyClaims;
use Cmsvt\OpenEMR\Modules\Customizations\Billing\Nightly\Policy;
use Cmsvt\OpenEMR\Modules\Customizations\Billing\Nightly\UnbilledClaim;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Billing\NightlyClaimHolds;
use Composer\Autoload\ClassLoader;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\Utils\SQLUpgradeService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

class NightlyClaimHoldsTest extends TestCase
{
    private const MODULES = '/interface/modules/custom_modules/';

    /** Made-up ids nothing else has; cleanup removes their rows. */
    private const PID = 990021;
    private const BATCH = 990021;
    private const DAY = '2026-11-05';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
        }
        $modules = dirname(__DIR__, 5) . self::MODULES;
        $loader->addPsr4('Cmsvt\\OpenEMR\\Modules\\GiffordCharges\\', $modules . 'oe-module-gifford-charges/src/');
        $loader->addPsr4('Cmsvt\\OpenEMR\\Modules\\Customizations\\', $modules . 'oe-module-cmsvt/src/');
        if (!QueryUtils::existsTable('gifford_charge_line')) {
            $install = new SQLUpgradeService();
            $install->setRenderOutputToScreen(false);
            $install->setThrowExceptionOnError(true);
            $install->upgradeFromSqlFile('table.sql', $modules . 'oe-module-gifford-charges');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    public function testTheNightlyRunReachesTheListener(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(NightlyClaimHolds::EVENT_NAME, (new NightlyClaimHolds())->apply(...));

        $claims = NightlyClaims::sort([$this->claim(payer: 'GENERIC COMMERCIAL')], $dispatcher);

        $this->assertSame(['generic payer' => 1], $claims->byReason());
    }

    public function testAGenericPayerIsHeld(): void
    {
        $this->assertSame(['generic payer'], $this->reasons($this->claim(payer: 'GENERIC COMMERCIAL')));
        $this->assertSame([], $this->reasons($this->claim(payer: 'General Plan')));
    }

    public function testALungScreeningNeedsASmokingStatus(): void
    {
        $this->assertSame(
            ['lung screening without a smoking status'],
            $this->reasons($this->claim(codes: ['71271'], diagnoses: ['Z12.2', 'F17.200']))
        );
        $this->assertSame([], $this->reasons($this->claim(codes: ['71271'], diagnoses: ['Z12.2', 'F17.211'])));
        $this->assertSame([], $this->reasons($this->claim(codes: ['71271'], diagnoses: ['Z87891'])));
    }

    public function testALineOfTheSameDayStillWaitingHoldsTheClaim(): void
    {
        $this->line('posted', self::DAY, 1);
        $this->line('held', self::DAY);
        $this->assertSame(['a Gifford line of the same day is not posted'], $this->reasons($this->claim()));
    }

    public function testAWaitingLineOfAnotherDayDoesNot(): void
    {
        $this->line('posted', self::DAY, 1);
        $this->line('held', '2026-11-06');
        $this->line('skipped', self::DAY);
        $this->assertSame([], $this->reasons($this->claim()));
    }

    public function testAnotherVisitBilledThatDayHoldsTheClaim(): void
    {
        $this->line('posted', self::DAY, 1);
        $this->visit(1, self::DAY, 0);
        $this->visit(2, '2026-11-06', 1);
        $this->assertSame([], $this->reasons($this->claim()));

        $this->visit(3, self::DAY, 1);
        $this->assertSame(['another visit that day is already billed'], $this->reasons($this->claim()));
    }

    /**
     * @return list<string>
     */
    private function reasons(UnbilledClaim $claim): array
    {
        $event = new ClaimHoldsEvent([$claim]);
        (new NightlyClaimHolds())->apply($event);

        return $event->reasonsFor($claim);
    }

    /**
     * @param list<string> $codes
     * @param list<string> $diagnoses
     */
    private function claim(string $payer = 'Test Payer', array $codes = ['71046'], array $diagnoses = ['R05.9']): UnbilledClaim
    {
        return new UnbilledClaim(
            pid: self::PID,
            encounter: 1,
            day: self::DAY,
            codes: $codes,
            diagnoses: $diagnoses,
            charges: 40.0,
            levelClosed: 0,
            insured: true,
            payer: new Policy(1, 'primary', 1, '', '', $payer, 1, 'Test Partner'),
            sentBefore: false,
            partBilled: false,
            authorized: true,
            justified: true,
        );
    }

    private function line(string $status, string $day, ?int $encounter = null): void
    {
        QueryUtils::sqlInsert(
            "INSERT INTO `gifford_charge_line` (`batch_id`, `line_number`, `mrn`, `date_of_service`, `raw_json`, `problems_json`, `status`, `pid`, `encounter`, `updated_at`)"
            . " VALUES (?, 2, 'NIGHTLYTEST', ?, '{}', '[]', ?, ?, ?, NOW())",
            [self::BATCH, $day, $status, $encounter === null ? null : self::PID, $encounter]
        );
    }

    private function visit(int $encounter, string $day, int $billed): void
    {
        QueryUtils::sqlInsert(
            "INSERT INTO `form_encounter` (`date`, `pid`, `encounter`) VALUES (?, ?, ?)",
            [$day . ' 08:00:00', self::PID, $encounter]
        );
        QueryUtils::sqlInsert(
            "INSERT INTO `billing` (`date`, `pid`, `encounter`, `code_type`, `code`, `billed`, `authorized`, `activity`) VALUES (NOW(), ?, ?, 'CPT4', '71046', ?, 1, 1)",
            [self::PID, $encounter, $billed]
        );
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException("DELETE FROM `gifford_charge_line` WHERE `batch_id` = ?", [self::BATCH]);
        QueryUtils::sqlStatementThrowException("DELETE FROM `form_encounter` WHERE `pid` = ?", [self::PID]);
        QueryUtils::sqlStatementThrowException("DELETE FROM `billing` WHERE `pid` = ?", [self::PID]);
    }
}
