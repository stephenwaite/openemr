<?php

/**
 * Finds a claim in the X12 files a site keeps: documents/edi (claim batches and, under history,
 * what came back) and documents/era (remittances uploaded or received for posting)
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026-2027 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\ClaimFiles;

final readonly class ClaimFileFinder
{
    private const DIRECTORIES = ['edi', 'era'];

    /**
     * @param string $documentsDirectory the site's documents directory
     */
    public function __construct(private string $documentsDirectory)
    {
    }

    public function find(ClaimId $claimId): ClaimFileSearch
    {
        $paths = [];
        $unreadable = [];
        foreach (self::DIRECTORIES as $directory) {
            if (is_dir($this->documentsDirectory . '/' . $directory)) {
                $listing = $this->list($directory);
                $paths = [...$paths, ...$listing['files']];
                $unreadable = [...$unreadable, ...$listing['unreadable']];
            }
        }

        $archives = 0;
        /** @var array<string, ClaimFile> $found by checksum */
        $found = [];
        foreach ($paths as $path) {
            if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'zip') {
                $archives++;
                continue;
            }
            $fullPath = $this->documentsDirectory . '/' . $path;
            $text = is_readable($fullPath) ? file_get_contents($fullPath) : false;
            if ($text === false) {
                $unreadable[] = $path;
                continue;
            }
            // Most files are other claims', so look for the number before splitting the file.
            if (!str_contains($text, (string) $claimId->encounter)) {
                continue;
            }
            $excerpts = ClaimExcerptReader::read($text, $claimId);
            if ($excerpts === []) {
                continue;
            }
            $modified = (new \DateTimeImmutable('@' . (int) filemtime($fullPath)))
                ->setTimezone(new \DateTimeZone(date_default_timezone_get()));
            $checksum = hash('sha256', $text);
            $same = $found[$checksum] ?? null;
            $found[$checksum] = $same === null
                ? new ClaimFile([$path], $modified, $excerpts)
                : new ClaimFile([...$same->paths, $path], min($same->modified, $modified), $excerpts);
        }

        $files = array_values($found);
        usort($files, static fn(ClaimFile $a, ClaimFile $b): int => [$a->modified, $a->paths] <=> [$b->modified, $b->paths]);

        return new ClaimFileSearch($files, $unreadable, $archives);
    }

    /**
     * @return array{files: list<string>, unreadable: list<string>} every file below the directory,
     *                                                              and the folders that could not be read
     */
    private function list(string $directory): array
    {
        $path = $this->documentsDirectory . '/' . $directory;
        $names = is_readable($path) ? scandir($path) : false;
        if ($names === false) {
            return ['files' => [], 'unreadable' => [$directory]];
        }
        $files = [];
        $unreadable = [];
        foreach (array_diff($names, ['.', '..']) as $name) {
            if (!is_dir($path . '/' . $name)) {
                $files[] = $directory . '/' . $name;
            } elseif (!is_link($path . '/' . $name)) {
                $below = $this->list($directory . '/' . $name);
                $files = [...$files, ...$below['files']];
                $unreadable = [...$unreadable, ...$below['unreadable']];
            }
        }
        return ['files' => $files, 'unreadable' => $unreadable];
    }
}
