<?php

/**
 * Isolated tests for the billing:claim-show console command
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026-2027 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\ClaimFiles;

use OpenEMR\Billing\ClaimFiles\ClaimId;
use OpenEMR\Billing\ClaimFiles\ClaimVersion;
use OpenEMR\Billing\ClaimFiles\ClaimVersionRepository;
use OpenEMR\Common\Command\ClaimShowCommand;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class ClaimShowCommandTest extends TestCase
{
    private string $site;

    protected function setUp(): void
    {
        $this->site = sys_get_temp_dir() . '/claim-show-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->site . '/documents/edi');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->site);
    }

    public function testHistoryAndFilesAreShown(): void
    {
        $files = new Filesystem();
        $files->dumpFile($this->site . '/documents/edi/batch.txt', X12Sample::claim());
        $files->dumpFile($this->site . '/documents/era/remit.edi', X12Sample::remittance());
        $files->dumpFile($this->site . '/documents/edi/history/archive/2025.zip', 'PK');

        $tester = $this->tester(new ClaimId(7, 1234), [
            new ClaimVersion(1, 2, 1, 'Example Payer', '2026-11-03 12:00:00', '2026-11-03 12:00:01', 'batch.txt', 'X12'),
            new ClaimVersion(2, 7, 1, 'Example Payer', '2026-11-20 08:00:00', '', 'CO_16', ''),
        ]);

        self::assertSame(Command::SUCCESS, $tester->execute(['encounter' => '1234']));
        $display = $tester->getDisplay();
        self::assertStringContainsString('1  2026-11-03 12:00:00  billed  primary Example Payer  X12  batch.txt', $display);
        self::assertStringContainsString('2  2026-11-20 08:00:00  denied  primary Example Payer  reason CO_16', $display);
        self::assertStringContainsString('edi/batch.txt', $display);
        self::assertStringContainsString('CLM*7-1234*98.50', $display);
        self::assertStringContainsString('CLP*7-1234*1*98.50*88.50**MB*ICN123', $display);
        self::assertMatchesRegularExpression('/277 claim status files\s+none found/', $display);
        self::assertStringContainsString('Not searched: 1 zip archive(s)', $display);
        foreach (['SECRETLAST', 'MEMBER99', 'PATIENT RD', '19600229', 'E119', 'GROUP9', 'BANKACCOUNT'] as $private) {
            self::assertStringNotContainsString($private, $display);
        }
    }

    public function testEncounterNeverBilled(): void
    {
        $tester = $this->tester(new ClaimId(7, 1234), []);

        self::assertSame(Command::SUCCESS, $tester->execute(['encounter' => '1234']));
        self::assertStringContainsString('never billed', $tester->getDisplay());
        self::assertSame(3, substr_count($tester->getDisplay(), 'none found'));
    }

    public function testUnreadableFileFailsAndIsNamed(): void
    {
        symlink($this->site . '/gone', $this->site . '/documents/edi/broken.txt');
        $tester = $this->tester(new ClaimId(7, 1234), []);

        self::assertSame(Command::FAILURE, $tester->execute(['encounter' => '1234']));
        self::assertMatchesRegularExpression('#Could not be read:\s+edi/broken\.txt#', $tester->getDisplay());
    }

    public function testUnknownEncounterFails(): void
    {
        $tester = $this->tester(null, []);

        self::assertSame(Command::FAILURE, $tester->execute(['encounter' => '1234']));
        self::assertStringContainsString('There is no encounter 1234', $tester->getDisplay());
    }

    public function testEncounterMustBeANumber(): void
    {
        $tester = $this->tester(null, []);

        self::assertSame(Command::INVALID, $tester->execute(['encounter' => '7-1234']));
    }

    /**
     * @param list<ClaimVersion> $versions
     */
    private function tester(?ClaimId $claimId, array $versions): CommandTester
    {
        $repository = $this->createStub(ClaimVersionRepository::class);
        $repository->method('claimId')->willReturn($claimId);
        $repository->method('versions')->willReturn($versions);
        $command = new ClaimShowCommand($repository);
        $command->setGlobalsBag(new OEGlobalsBag(['OE_SITE_DIR' => $this->site]));

        return new CommandTester($command);
    }
}
