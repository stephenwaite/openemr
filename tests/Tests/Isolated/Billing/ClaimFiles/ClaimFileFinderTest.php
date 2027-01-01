<?php

/**
 * Isolated tests for searching a site's stored X12 files
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026-2027 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\ClaimFiles;

use OpenEMR\Billing\ClaimFiles\ClaimFileFinder;
use OpenEMR\Billing\ClaimFiles\ClaimFileKind;
use OpenEMR\Billing\ClaimFiles\ClaimId;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ClaimFileFinderTest extends TestCase
{
    private string $documents;

    protected function setUp(): void
    {
        $this->documents = sys_get_temp_dir() . '/claim-files-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->documents);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->documents);
    }

    public function testFilesAreFoundInEveryFolderOldestFirst(): void
    {
        $this->store('era/remit.edi', X12Sample::remittance(), 300);
        $this->store('edi/history/f277/status.277', X12Sample::status(), 200);
        $this->store('edi/batch.txt', X12Sample::claim(), 100);
        $this->store('edi/process_bills.log', 'claim 7-1234', 50);
        $this->store('elsewhere/batch.txt', X12Sample::claim(), 50);

        $search = (new ClaimFileFinder($this->documents))->find(new ClaimId(7, 1234));

        self::assertSame(
            [['edi/batch.txt'], ['edi/history/f277/status.277'], ['era/remit.edi']],
            array_column($search->files, 'paths')
        );
        self::assertSame(100, $search->files[0]->modified->getTimestamp());
        self::assertCount(1, $search->ofKind(ClaimFileKind::Remittance));
        self::assertSame(['era/remit.edi'], $search->ofKind(ClaimFileKind::Remittance)[0]['file']->paths);
        self::assertSame([], $search->unreadable);
    }

    public function testRemittanceKeptInBothPlacesIsShownOnce(): void
    {
        $this->store('era/remit.edi', X12Sample::remittance(), 100);
        $this->store('edi/history/f835/remit.835', X12Sample::remittance(), 300);

        $search = (new ClaimFileFinder($this->documents))->find(new ClaimId(7, 1234));

        self::assertCount(1, $search->files);
        self::assertSame(['edi/history/f835/remit.835', 'era/remit.edi'], $search->files[0]->paths);
        self::assertSame(100, $search->files[0]->modified->getTimestamp());
    }

    public function testArchivesAreCountedAndUnreadableFilesNamed(): void
    {
        $this->store('edi/history/archive/2025.zip', 'PK', 100);
        // A link to a file that is gone: unreadable for any user, root included.
        symlink($this->documents . '/gone', $this->documents . '/edi/broken.txt');

        $search = (new ClaimFileFinder($this->documents))->find(new ClaimId(7, 1234));

        self::assertSame([], $search->files);
        self::assertSame(1, $search->archives);
        self::assertSame(['edi/broken.txt'], $search->unreadable);
    }

    public function testSiteWithNoFilesFindsNothing(): void
    {
        $search = (new ClaimFileFinder($this->documents))->find(new ClaimId(7, 1234));

        self::assertSame([], $search->files);
        self::assertSame([], $search->unreadable);
    }

    private function store(string $path, string $content, int $modified): void
    {
        (new Filesystem())->dumpFile($this->documents . '/' . $path, $content);
        touch($this->documents . '/' . $path, $modified);
    }
}
