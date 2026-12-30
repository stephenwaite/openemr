<?php

/**
 * The charge files on RRMC's server, for step 1 to show and suggest one from:
 * the oldest one newer than every file we have, so a skipped week comes
 * first; the newest when we have them all, or none.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\RrmcCharges\ChargeFile;

final readonly class RemoteChargeFiles
{
    /** @var list<RemoteChargeFile> newest day first */
    private array $files;

    /**
     * @param iterable<RemoteChargeFile> $files
     */
    public function __construct(iterable $files)
    {
        $sorted = [];
        foreach ($files as $file) {
            $sorted[] = $file;
        }
        usort($sorted, static fn(RemoteChargeFile $a, RemoteChargeFile $b): int => $b->day <=> $a->day);
        $this->files = $sorted;
    }

    /**
     * @return list<RemoteChargeFile>
     */
    public function newest(int $count): array
    {
        return array_slice($this->files, 0, $count);
    }

    public function suggested(): ?RemoteChargeFile
    {
        $newest = $this->files[0] ?? null;
        $suggested = $newest;
        foreach ($this->files as $file) {
            if ($file->fetched) {
                return $suggested;
            }
            $suggested = $file;
        }
        return $newest;
    }
}
