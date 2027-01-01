<?php

/**
 * One accession of a posted encounter with the radiology report Gifford sent for it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Review;

final readonly class EncounterReport
{
    /**
     * @param string $dateOfService yyyy-mm-dd, or '' when the line's date did not parse
     * @param list<string> $codes the accession's charge codes as they posted to this encounter
     * @param string $radiologist the rendering provider as Gifford named them, or ''
     * @param non-empty-list<ReportView> $reports each version of the report Gifford sent, in the order sent:
     *        more than one when a later file sent the accession again with a changed report
     * @param string $referrer the referring provider as Gifford named them, or ''. On an encounter shared
     *        by two visits it may be another than the encounter's
     */
    public function __construct(
        public string $accession,
        public string $dateOfService,
        public array $codes,
        public string $radiologist,
        public string $radiologistNpi,
        public array $reports,
        public string $referrer = '',
        public string $referrerNpi = '',
    ) {
    }
}
