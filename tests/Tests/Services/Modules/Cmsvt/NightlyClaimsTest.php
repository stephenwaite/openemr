<?php

/**
 * Database tests for the claims the nightly command counts as ready or held.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\Cmsvt;

use Cmsvt\OpenEMR\Modules\Customizations\Billing\Nightly\ClaimHoldsEvent;
use Cmsvt\OpenEMR\Modules\Customizations\Billing\Nightly\NightlyClaims;
use Cmsvt\OpenEMR\Modules\Customizations\Billing\Nightly\UnbilledClaim;
use Cmsvt\OpenEMR\Modules\Customizations\Billing\Nightly\UnbilledClaimRepository;
use Cmsvt\OpenEMR\Modules\Customizations\Command\NightlyClaimsCommand;
use Composer\Autoload\ClassLoader;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;

class NightlyClaimsTest extends TestCase
{
    /** Made-up ids nothing else has; cleanup removes their rows. */
    private const PID = 990011;
    private const PARTNER = 990011;
    private const PAYER = 990011;
    private const SECOND_PAYER = 990012;
    private const PAPER_PAYER = 990013;
    private const DAY = '2026-11-05';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
        }
        $loader->addPsr4(
            'Cmsvt\\OpenEMR\\Modules\\Customizations\\',
            dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-cmsvt/src/'
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
        QueryUtils::sqlInsert("INSERT INTO `x12_partners` (`id`, `name`) VALUES (?, 'Nightly Test Partner')", [self::PARTNER]);
        $this->company(self::PAYER, 'Nightly Test Payer', self::PARTNER);
        $this->company(self::SECOND_PAYER, 'Nightly Test Supplement', self::PARTNER);
        $this->company(self::PAPER_PAYER, 'Nightly Test Paper', null);
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    public function testAVisitNeverBilledIsReadyForItsPrimary(): void
    {
        $this->policy('primary', self::PAYER);
        $this->visit(1);
        $this->line(1, 'ICD10', 'R05.9', '', 0);
        $this->line(1, 'CPT4', '71046', 'ICD10|R05.9:', 40.5);
        $this->line(1, 'CPT4', '71250', 'ICD10|R05.9:', 100);

        $claims = $this->claims();

        $this->assertCount(1, $claims->ready);
        $this->assertSame([], $claims->held);
        $this->assertSame(['71046', '71250'], $claims->ready[0]->codes);
        $this->assertSame('Nightly Test Payer', $claims->ready[0]->payer?->companyName);
        $this->assertSame(
            ['Nightly Test Partner' => ['claims' => 1, 'resubmitted' => 0, 'charges' => 140.5]],
            $claims->byPartner()
        );
    }

    public function testABilledVisitIsNotCountedAndAFailedOneIs(): void
    {
        $this->policy('primary', self::PAYER);
        $this->visit(1);
        $this->line(1, billed: 1, process: 2);
        $this->visit(2);
        $this->line(2, billed: 1, process: 3);

        $this->assertSame([self::PID . '-2'], array_map(static fn (UnbilledClaim $c): string => $c->key(), $this->claims()->ready));
    }

    public function testAReopenedClaimIsReadyAndCountedAsResent(): void
    {
        $this->policy('primary', self::PAYER);
        $this->visit(1);
        $this->line(1);
        $this->claim(1, 1, 2);
        $this->claim(1, 2, 1);

        $this->assertSame(1, $this->claims()->byPartner()['Nightly Test Partner']['resubmitted']);
    }

    public function testAClaimRowThatNeverWentOutIsNotResent(): void
    {
        $this->policy('primary', self::PAYER);
        $this->visit(1);
        $this->line(1);
        $this->claim(1, 1, 1);

        $this->assertSame(0, $this->claims()->byPartner()['Nightly Test Partner']['resubmitted']);
    }

    public function testAVisitBilledInPartIsHeld(): void
    {
        $this->policy('primary', self::PAYER);
        $this->visit(1);
        $this->line(1, billed: 1, process: 2);
        $this->line(1);

        $this->assertSame(['part of the visit is already billed' => 1], $this->claims()->byReason());
    }

    public function testASecondaryIsHeldForACrossoverCheck(): void
    {
        $this->policy('primary', self::PAYER);
        $this->policy('secondary', self::SECOND_PAYER);
        $this->visit(1, levelClosed: 1);
        $this->line(1);

        $claims = $this->claims();

        $this->assertSame(['secondary: check that it did not cross over' => 1], $claims->byReason());
        $this->assertSame('Nightly Test Supplement', $claims->held[0]['claim']->payer?->companyName);
    }

    public function testAPrimaryThatFinishedWithNoSecondaryLeavesNoPayer(): void
    {
        $this->policy('primary', self::PAYER);
        $this->visit(1, levelClosed: 1);
        $this->line(1);

        $this->assertSame(['no payer left to bill' => 1], $this->claims()->byReason());
    }

    public function testInsuranceThatEndedBeforeTheVisitDoesNotCount(): void
    {
        $this->policy('primary', self::PAYER, end: '2026-10-31');
        $this->visit(1);
        $this->line(1);

        $this->assertSame(['no insurance on the date of service' => 1], $this->claims()->byReason());
    }

    public function testEveryProblemWithAVisitIsGiven(): void
    {
        $this->policy('primary', self::PAPER_PAYER);
        $this->visit(1);
        $this->line(1, justify: '', authorized: 0);

        $this->assertSame(
            ['a line is not authorized', 'a line has no diagnosis', 'payer has no X12 partner'],
            $this->claims()->held[0]['reasons']
        );
    }

    public function testAModuleCanHoldAClaim(): void
    {
        $this->policy('primary', self::PAYER);
        $this->visit(1);
        $this->line(1);
        $this->visit(2);
        $this->line(2);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ClaimHoldsEvent::EVENT_NAME, static function (ClaimHoldsEvent $event): void {
            foreach ($event->claims as $claim) {
                if ($claim->pid === self::PID && $claim->encounter === 2) {
                    $event->hold($claim, 'test hold');
                }
            }
        });

        $claims = $this->claims($dispatcher);

        $this->assertSame(['test hold' => 1], $claims->byReason());
        $this->assertCount(1, $claims->ready);
    }

    public function testTheCommandListsHeldClaimsAndChangesNothing(): void
    {
        $this->policy('primary', self::PAYER);
        $this->visit(1);
        $this->line(1);
        $this->visit(2);
        $this->line(2, justify: '');
        $before = $this->stored();

        $tester = new CommandTester(new NightlyClaimsCommand(new EventDispatcher()));
        $this->assertSame(Command::SUCCESS, $tester->execute(['--list' => true, '--through' => self::DAY]));

        $display = $tester->getDisplay();
        $this->assertMatchesRegularExpression('/Nightly Test Partner\s+1\s+0\s+40\.00/', $display);
        $this->assertStringContainsString(self::PID . '-2 ' . self::DAY . ' 71046: a line has no diagnosis', $display);
        $this->assertStringContainsString('Nothing was sent.', $display);
        $this->assertSame($before, $this->stored());
    }

    public function testThroughLeavesLaterVisitsOutAndMustBeADate(): void
    {
        $this->policy('primary', self::PAYER);
        $this->visit(1);
        $this->line(1);

        $tester = new CommandTester(new NightlyClaimsCommand(new EventDispatcher()));
        $tester->execute(['--through' => '2026-11-04']);
        $this->assertStringNotContainsString('Nightly Test Partner', $tester->getDisplay());
        $this->assertSame(Command::INVALID, $tester->execute(['--through' => '2026-11-31']));
    }

    private function claims(EventDispatcher $dispatcher = new EventDispatcher()): NightlyClaims
    {
        $mine = array_values(array_filter(
            (new UnbilledClaimRepository())->all(),
            static fn (UnbilledClaim $c): bool => $c->pid === self::PID
        ));

        return NightlyClaims::sort($mine, $dispatcher);
    }

    /**
     * @return array<mixed>
     */
    private function stored(): array
    {
        return [
            QueryUtils::fetchRecords("SELECT * FROM `billing` WHERE `pid` = ? ORDER BY `id`", [self::PID]),
            QueryUtils::fetchRecords("SELECT * FROM `claims` WHERE `patient_id` = ?", [self::PID]),
            QueryUtils::fetchRecords("SELECT * FROM `form_encounter` WHERE `pid` = ? ORDER BY `id`", [self::PID]),
        ];
    }

    private function company(int $id, string $name, ?int $partner): void
    {
        QueryUtils::sqlInsert(
            "INSERT INTO `insurance_companies` (`id`, `name`, `x12_default_partner_id`) VALUES (?, ?, ?)",
            [$id, $name, $partner]
        );
    }

    private function policy(string $type, int $company, ?string $end = null): void
    {
        QueryUtils::sqlInsert(
            "INSERT INTO `insurance_data` (`pid`, `type`, `provider`, `date`, `date_end`) VALUES (?, ?, ?, '2026-01-01', ?)",
            [self::PID, $type, (string) $company, $end]
        );
    }

    private function visit(int $encounter, int $levelClosed = 0): void
    {
        QueryUtils::sqlInsert(
            "INSERT INTO `form_encounter` (`date`, `pid`, `encounter`, `last_level_closed`) VALUES (?, ?, ?, ?)",
            [self::DAY . ' 10:30:00', self::PID, $encounter, $levelClosed]
        );
    }

    private function line(
        int $encounter,
        string $type = 'CPT4',
        string $code = '71046',
        string $justify = 'ICD10|R05.9:',
        float $fee = 40,
        int $billed = 0,
        int $process = 0,
        int $authorized = 1,
    ): void {
        QueryUtils::sqlInsert(
            "INSERT INTO `billing` (`date`, `pid`, `encounter`, `code_type`, `code`, `justify`, `fee`, `billed`, `bill_process`, `authorized`, `activity`)"
            . " VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)",
            [self::PID, $encounter, $type, $code, $justify, $fee, $billed, $process, $authorized]
        );
    }

    private function claim(int $encounter, int $version, int $status): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `claims` (`patient_id`, `encounter_id`, `version`, `status`) VALUES (?, ?, ?, ?)",
            [self::PID, $encounter, $version, $status]
        );
    }

    private function cleanUp(): void
    {
        foreach (['billing', 'form_encounter', 'insurance_data'] as $table) {
            QueryUtils::sqlStatementThrowException("DELETE FROM `$table` WHERE `pid` = ?", [self::PID]);
        }
        QueryUtils::sqlStatementThrowException("DELETE FROM `claims` WHERE `patient_id` = ?", [self::PID]);
        QueryUtils::sqlStatementThrowException(
            "DELETE FROM `insurance_companies` WHERE `id` IN (?, ?, ?)",
            [self::PAYER, self::SECOND_PAYER, self::PAPER_PAYER]
        );
        QueryUtils::sqlStatementThrowException("DELETE FROM `x12_partners` WHERE `id` = ?", [self::PARTNER]);
    }
}
