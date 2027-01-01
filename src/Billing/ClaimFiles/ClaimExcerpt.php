<?php

/**
 * The segments of one X12 transaction that are about one claim
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026-2027 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\ClaimFiles;

final readonly class ClaimExcerpt
{
    /**
     * @param list<string> $segments elements joined by `*`, whatever separator the file uses
     */
    public function __construct(
        public ClaimFileKind $kind,
        public array $segments,
    ) {
    }
}
