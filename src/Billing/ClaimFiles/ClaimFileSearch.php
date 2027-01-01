<?php

/**
 * What a search of the stored X12 files found, and what it could not look at
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026-2027 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\ClaimFiles;

final readonly class ClaimFileSearch
{
    /**
     * @param list<ClaimFile> $files      oldest first
     * @param list<string>    $unreadable files and folders that could not be read
     * @param int             $archives   zip files, whose contents are not searched
     */
    public function __construct(
        public array $files,
        public array $unreadable,
        public int $archives,
    ) {
    }

    /**
     * @return list<array{file: ClaimFile, excerpts: list<ClaimExcerpt>}>
     */
    public function ofKind(ClaimFileKind $kind): array
    {
        $found = [];
        foreach ($this->files as $file) {
            $excerpts = array_values(array_filter(
                $file->excerpts,
                static fn(ClaimExcerpt $excerpt): bool => $excerpt->kind === $kind
            ));
            if ($excerpts !== []) {
                $found[] = ['file' => $file, 'excerpts' => $excerpts];
            }
        }
        return $found;
    }
}
