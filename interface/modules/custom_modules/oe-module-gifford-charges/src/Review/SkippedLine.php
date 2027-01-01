<?php

/**
 * A charge line a person skipped, as the review page lists it so the skip can be undone.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Review;

final readonly class SkippedLine
{
    /**
     * @param string $skippedAt when it was skipped (the line's last change), Y-m-d H:i:s
     */
    public function __construct(
        public int $id,
        public string $fileName,
        public int $lineNumber,
        public string $patientName,
        public string $mrn,
        public string $visitNumber,
        public string $dateOfService,
        public string $code,
        public string $accession,
        public string $skippedAt,
    ) {
    }
}
