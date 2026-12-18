<?php

/**
 * MIPS 485: Psoriasis: Improvement in Patient-Reported Itch Severity (2026 spec, v10.0).
 *
 * A visit measure. Lists patients 8 or older with at least two qualifying visits in the
 * year that have psoriasis (L40.0-L40.4, L40.8, L40.9; not L40.5x) coded on the visit
 * itself. The first such visit is the index visit; M1196 on it (index itch score of 4
 * or more) puts the patient in the denominator. Every later qualifying visit is its own
 * case and needs M1197 (Met) or M1198 (Not Met).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Margaret Haywood <openemr@cmsvt.com>
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\Customizations\Mips\Measures;

use Cmsvt\OpenEMR\Modules\Customizations\Mips\MipsCodeEntry;
use Cmsvt\OpenEMR\Modules\Customizations\Mips\MipsCriterion;
use Cmsvt\OpenEMR\Modules\Customizations\Mips\MipsData;
use Cmsvt\OpenEMR\Modules\Customizations\Mips\MipsEncounter;
use Cmsvt\OpenEMR\Modules\Customizations\Mips\MipsMeasure;
use Cmsvt\OpenEMR\Modules\Customizations\Mips\MipsPatient;
use Cmsvt\OpenEMR\Modules\Customizations\Mips\MipsPeriod;
use Cmsvt\OpenEMR\Modules\Customizations\Mips\MipsReport;
use Cmsvt\OpenEMR\Modules\Customizations\Mips\MipsRepository;
use Cmsvt\OpenEMR\Modules\Customizations\Mips\MipsRole;
use Cmsvt\OpenEMR\Modules\Customizations\Mips\MipsRows;
use Cmsvt\OpenEMR\Modules\Customizations\Mips\MipsStatus;

final readonly class Measure485 implements MipsMeasure
{
    public const MIN_AGE = 8;
    public const MIN_VISITS = 2;
    /** Diagnosis history shown from this many months before the year (reference only). */
    public const DX_LOOKBACK_MONTHS = 12;
    public const MIN_INDEX_SCORE = 4;
    public const MIN_REDUCTION = 3;

    /** 99242-99245 are non-covered by Medicare and still count. */
    public const VISIT_CODES = [
        '98000', '98001', '98002', '98003', '98004', '98005', '98006', '98007', '98008',
        '98009', '98010', '98011', '98012', '98013', '98014', '98015', '98016',
        '99202', '99203', '99204', '99205', '99211', '99212', '99213', '99214', '99215',
        '99242', '99243', '99244', '99245',
    ];

    public const DENOMINATOR_CODE = 'M1196';

    /** L40.0-L40.4, L40.8, L40.9, with or without the dot; L40.5x does not qualify. */
    private const PSORIASIS_DX = "b.code_type = 'ICD10' AND (b.code LIKE 'L40.0%' OR b.code LIKE 'L400%'
        OR b.code LIKE 'L40.1%' OR b.code LIKE 'L401%' OR b.code LIKE 'L40.2%' OR b.code LIKE 'L402%'
        OR b.code LIKE 'L40.3%' OR b.code LIKE 'L403%' OR b.code LIKE 'L40.4%' OR b.code LIKE 'L404%'
        OR b.code LIKE 'L40.8%' OR b.code LIKE 'L408%' OR b.code LIKE 'L40.9%' OR b.code LIKE 'L409%')";

    public const NO_M1196 = 'Index M1196 not entered';
    public const M1196_NOT_ON_INDEX = 'M1196 not on the index visit';
    public const NUMERATOR_ON_INDEX = 'M1197/M1198 on the index visit';
    public const NO_FOLLOW_UP = 'No follow-up visits yet';
    public const COLUMNS = ['Index Visit', 'M1196', 'Follow-up Visits', 'Numerator Codes'];

    public function id(): string
    {
        return '485';
    }

    public function title(): string
    {
        return 'Psoriasis: Improvement in Patient-Reported Itch Severity';
    }

    public function denominatorLabel(): string
    {
        return 'M1196 on the index visit';
    }

    public function diagnosisLabel(): string
    {
        return 'Psoriasis Diagnosis History';
    }

    public function notes(): array
    {
        return [
            'Lists patients 8 or older with at least two qualifying visits in the year that have psoriasis (L40.0-L40.4, L40.8, L40.9) coded on the visit itself; L40.5x (psoriatic arthropathy) does not qualify. Patients with one such visit are not listed.',
            'The index visit is the first qualifying visit of the year; M1196 (index itch score of 4 or more on NRS, VRS or ItchyQuant) must be on its fee sheet. Patients with M1196 on the index visit are the denominator.',
            'This is a visit measure: every qualifying visit after the index visit is its own case and needs M1197 or M1198. Counts, completeness and the performance rate are per follow-up visit. The same scale must be used at the index and follow-up visits.',
        ];
    }

    public function codeLegend(): array
    {
        $thresholds = [];
        for ($score = 10; $score >= self::MIN_INDEX_SCORE; $score--) {
            $thresholds[] = $score . ': ' . ($score - self::MIN_REDUCTION) . ' or lower';
        }
        return [
            ['M1196', 'Denominator: index itch score of 4 or more on NRS, VRS or ItchyQuant (index visit)'],
            ['M1197', 'Met: itch score reduced by 3 or more points from the index score (each follow-up visit)'],
            ['M1198', 'Not Met: not reduced by 3 or more points, or no assessment at the follow-up visit'],
            ['Met when the follow-up score is (index: follow-up)', implode('; ', $thresholds)],
        ];
    }

    public function criterion(): MipsCriterion
    {
        return new MipsCriterion('numerator', 'Numerator (Itch Improvement, per visit)', [
            MipsStatus::forCode('M1197', 'Met', MipsRole::Met),
            MipsStatus::forCode('M1198', 'Not Met', MipsRole::NotMet),
        ], perVisit: true);
    }

    public function fetch(MipsPeriod $period, MipsRepository $repository): MipsData
    {
        $encounters = $repository->qualifyingEncounters(
            $period,
            self::VISIT_CODES,
            "TIMESTAMPDIFF(YEAR, p.DOB, fe.date) >= ?
             AND EXISTS (SELECT 1 FROM billing AS b
                          WHERE b.encounter = fe.encounter AND b.pid = fe.pid AND b.activity = 1
                            AND " . self::PSORIASIS_DX . ")",
            [self::MIN_AGE]
        );
        $pids = MipsRows::pids($encounters);
        return new MipsData(
            MipsRows::patientsFromEncounters(
                $encounters,
                $repository->diagnosisHistory(
                    $pids,
                    self::PSORIASIS_DX,
                    MipsPeriod::shift($period->start(), -self::DX_LOOKBACK_MONTHS),
                    $period->end()
                )
            ),
            $encounters,
            $repository->trackedCodes(
                $pids,
                [self::DENOMINATOR_CODE, ...$this->criterion()->codes()],
                $period->start(),
                $period->end()
            ),
        );
    }

    public function build(MipsPeriod $period, MipsData $data): MipsReport
    {
        $index = MipsRows::index($data);
        $criterion = $this->criterion();
        $patients = [];
        foreach ($data->patients as $row) {
            $pid = MipsRows::int($row, 'pid');
            $encounters = $index->encounters($pid);
            if (count($encounters) < self::MIN_VISITS) {
                continue;
            }
            // Oldest first: the first is the index visit.
            $visits = $encounters;
            usort(
                $visits,
                static fn(MipsEncounter $a, MipsEncounter $b): int => [$a->date, $a->encounter] <=> [$b->date, $b->encounter]
            );
            $indexVisit = $visits[0];

            $codes = MipsCodeEntry::filter(
                $index->codes($pid),
                [self::DENOMINATOR_CODE, ...$criterion->codes()],
                $period->start(),
                $period->end()
            );
            $byEncounter = [];
            foreach ($codes as $entry) {
                $byEncounter[$entry->encounter][] = $entry;
            }
            $m1196 = MipsCodeEntry::filter($codes, [self::DENOMINATOR_CODE], $period->start(), $period->end());
            $m1196OnIndex = array_filter($m1196, static fn(MipsCodeEntry $e): bool => $e->encounter === $indexVisit->encounter);
            $inDenominator = $m1196OnIndex !== [];
            $numeratorCodes = MipsCodeEntry::filter($codes, $criterion->codes(), $period->start(), $period->end());

            $flags = [];
            if (!$inDenominator) {
                $flags[] = $m1196 === [] ? self::NO_M1196 : self::M1196_NOT_ON_INDEX;
            }
            if (array_filter($numeratorCodes, static fn(MipsCodeEntry $e): bool => $e->encounter === $indexVisit->encounter) !== []) {
                $flags[] = self::NUMERATOR_ON_INDEX;
            }

            $visitStatuses = [];
            $followUps = [];
            foreach (array_slice($visits, 1) as $visit) {
                $status = $criterion->visitStatus($byEncounter[$visit->encounter] ?? []);
                $visitStatuses[$visit->encounter] = $status;
                $followUps[] = $visit->day() . ': ' . $status->label;
            }

            $patients[] = MipsPatient::fromRow(
                $row,
                $encounters,
                $inDenominator,
                [$criterion->key => $criterion->visitSummary($visitStatuses, self::NO_FOLLOW_UP)],
                [
                    'Index Visit' => [$indexVisit->day()],
                    'M1196' => MipsCodeEntry::labels($m1196),
                    'Follow-up Visits' => $followUps,
                    'Numerator Codes' => MipsCodeEntry::labels($numeratorCodes),
                ],
                $flags,
                [$criterion->key => $visitStatuses],
            );
        }
        return new MipsReport($this, $period, [$criterion], $patients, self::COLUMNS);
    }
}
