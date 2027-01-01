<?php

/**
 * A stored X12 file that holds the claim looked for
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026-2027 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\ClaimFiles;

final readonly class ClaimFile
{
    /**
     * @param list<string>                 $paths    below the site's documents directory; more than one
     *                                               when the same content is stored twice
     * @param non-empty-list<ClaimExcerpt> $excerpts
     */
    public function __construct(
        public array $paths,
        public \DateTimeImmutable $modified,
        public array $excerpts,
    ) {
    }
}
