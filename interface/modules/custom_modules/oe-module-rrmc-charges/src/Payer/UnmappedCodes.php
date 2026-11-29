<?php

/**
 * RRMC payer codes that step 3 could not place. Step 3 writes one err248 line
 * for each ("HOSP=<code> <MRN> <name> BAD HOSPITAL CODE"); this reads the
 * codes out of those lines and nothing else.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\RrmcCharges\Payer;

final class UnmappedCodes
{
    private const RECENT_FILES = 12;

    /**
     * @param iterable<string> $lines err248 lines
     * @return array<int|string, int> code => times seen
     */
    public static function inLines(iterable $lines): array
    {
        $codes = [];
        foreach ($lines as $line) {
            if (preg_match('/^HOSP=(\S+) .*BAD HOSPITAL CODE/', $line, $found) === 1) {
                $codes[$found[1]] = ($codes[$found[1]] ?? 0) + 1;
            }
        }
        ksort($codes, SORT_STRING);
        return $codes;
    }

    /**
     * The codes in the newest err248 files of a folder.
     *
     * @return array<int|string, int> code => times seen
     */
    public static function inFolder(string $errorDirectory): array
    {
        $files = glob($errorDirectory . 'err248-*');
        if ($files === false || $files === []) {
            return [];
        }
        usort($files, static fn(string $a, string $b): int => (int) filemtime($b) <=> (int) filemtime($a));
        $lines = [];
        foreach (array_slice($files, 0, self::RECENT_FILES) as $file) {
            $read = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($read !== false) {
                array_push($lines, ...$read);
            }
        }
        return self::inLines($lines);
    }
}
