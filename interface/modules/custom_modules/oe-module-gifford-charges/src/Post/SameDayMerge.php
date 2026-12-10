<?php

/**
 * What SameDayMerger did, or would do, with one encounter of a patient's day.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Post;

final readonly class SameDayMerge
{
    /**
     * @param ?int $into the encounter its charges went on (or would go on); null when it is left alone
     * @param ?MergeSkip $skipped why it is left alone; null when it is merged
     * @param array<string, mixed> $saved every row as it was before the merge, to undo it by hand; empty on a dry run
     */
    public function __construct(
        public int $pid,
        public string $dateOfService,
        public int $encounter,
        public ?int $into,
        public ?MergeSkip $skipped,
        public array $saved = [],
    ) {
    }
}
