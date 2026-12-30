<?php

/**
 * Tests for the charge file step 1 suggests from the files on RRMC's server.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\RrmcCharges;

require_once __DIR__ . '/autoload.php';

use Cmsvt\OpenEMR\Modules\RrmcCharges\ChargeFile\RemoteChargeFile;
use Cmsvt\OpenEMR\Modules\RrmcCharges\ChargeFile\RemoteChargeFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RemoteChargeFilesTest extends TestCase
{
    /**
     * @param array<string, bool> $fetched day => whether we have the file, in the server's order
     */
    #[Test]
    #[DataProvider('listings')]
    public function suggestsTheNextFileToFetch(array $fetched, ?string $expected): void
    {
        $files = self::files($fetched);

        $this->assertSame($expected, $files->suggested()?->day->format('Y-m-d'));
    }

    /**
     * @return iterable<string, array{array<string, bool>, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function listings(): iterable
    {
        yield 'one new file' => [['2026-12-13' => true, '2026-12-20' => false], '2026-12-20'];
        yield 'two new files: the older first' => [['2026-12-27' => false, '2026-12-13' => true, '2026-12-20' => false], '2026-12-20'];
        yield 'a gap older than our newest file is left alone' => [['2026-11-29' => false, '2026-12-13' => true, '2026-12-20' => false], '2026-12-20'];
        yield 'all fetched' => [['2026-12-13' => true, '2026-12-20' => true], '2026-12-20'];
        yield 'none fetched' => [['2026-12-13' => false, '2026-12-20' => false], '2026-12-20'];
        yield 'nothing on the server' => [[], null];
    }

    #[Test]
    public function listsTheNewestFirst(): void
    {
        $files = self::files(['2026-12-06' => true, '2026-12-20' => false, '2026-12-13' => true]);

        $this->assertSame(['2026-12-20', '2026-12-13'], array_map(static fn(RemoteChargeFile $file): string => $file->day->format('Y-m-d'), $files->newest(2)));
    }

    /**
     * @param array<string, bool> $fetched
     */
    private static function files(array $fetched): RemoteChargeFiles
    {
        $files = [];
        foreach ($fetched as $day => $have) {
            $files[] = new RemoteChargeFile($day . '.txt', new \DateTimeImmutable($day), null, $have);
        }
        return new RemoteChargeFiles($files);
    }
}
