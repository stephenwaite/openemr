<?php

/**
 * What one posting run did, in counts (no patient data).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Post;

final class PostResult
{
    public int $posted = 0;
    public int $held = 0;
    public int $duplicates = 0;
    public int $encountersCreated = 0;
    /** Visits whose charges went on the encounter of another visit of the patient that day. */
    public int $visitsJoined = 0;
    public int $patientsCreated = 0;
    /** Lines held for quality measure answers (counted in held too). */
    public int $measures = 0;
    /** Lines held for their diagnoses to be confirmed (counted in held too). */
    public int $diagnoses = 0;
    /** Reversal rows settled with nothing left for a person (Corrections). */
    public int $reversals = 0;
    /** Addendum rows settled with nothing left for a person (Corrections). */
    public int $addenda = 0;

    /** @return array<string, int> */
    public function toArray(): array
    {
        return [
            'posted' => $this->posted,
            'held' => $this->held,
            'duplicates' => $this->duplicates,
            'encounters_created' => $this->encountersCreated,
            'visits_joined' => $this->visitsJoined,
            'patients_created' => $this->patientsCreated,
            'measures' => $this->measures,
            'diagnoses' => $this->diagnoses,
            'reversals' => $this->reversals,
            'addenda' => $this->addenda,
        ];
    }
}
