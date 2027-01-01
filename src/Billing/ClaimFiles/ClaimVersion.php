<?php

/**
 * One row of an encounter's claim history: each time it was billed, reopened or denied
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026-2027 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\ClaimFiles;

final readonly class ClaimVersion
{
    private const STATUS_DENIED = 7;

    public function __construct(
        public int $version,
        public int $status,
        public int $payerLevel,
        public string $payerName,
        public string $billTime,
        public string $processTime,
        public string $processFile,
        public string $target,
    ) {
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            1 => 'not billed',
            2 => 'billed',
            6 => 'crossed over',
            self::STATUS_DENIED => 'denied',
            default => 'status ' . $this->status,
        };
    }

    public function payerLevelLabel(): string
    {
        return match ($this->payerLevel) {
            1 => 'primary',
            2 => 'secondary',
            3 => 'tertiary',
            default => '',
        };
    }

    /**
     * A denial keeps its reason codes where the other rows keep the batch file's name.
     */
    public function isDenied(): bool
    {
        return $this->status === self::STATUS_DENIED;
    }
}
