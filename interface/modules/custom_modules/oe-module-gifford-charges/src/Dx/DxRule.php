<?php

/**
 * Whether a suggested diagnosis posts as it is or waits for a coder.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Dx;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\VaCommunityCare;

/**
 * The diagnoses on a Gifford claim are coded from the radiologist's report, finding first.
 * A suggestion read from the report posts without a coder when its first code is high
 * confidence, every code is valid and it passes the coders' workbook checks. The codes
 * Gifford sent for the visit post instead on a film taken during surgery (theirs is the
 * surgical diagnosis), and when there is no suggestion or its first code is not high
 * confidence, if they pass the same checks. A coder confirms the rest on Fees > Gifford
 * Diagnoses.
 *
 * A screening mammogram needs none of that: the exam says the diagnosis (byExam()), as
 * the practice's own coding screen has always auto-coded it. So does a screening call
 * back: the additional imaging after a screening mammogram read as BI-RADS 0, which the
 * Vermont payers cover as part of the screening only with an abnormal-mammogram
 * diagnosis first (Vermont DFR insurance bulletin 200, for every Vermont plan; Blue Cross
 * VT provider handbook, section 6.7D). The additional views may come under the screening
 * code itself, with modifier 52 when one-sided, as the bulletin has it.
 */
final class DxRule
{
    public const HIGH = 'high';

    /** Gifford's location for films taken during surgery. */
    public const SURGERY_LOCATION = 'GMC.OR';

    /** The screening mammogram and its 3-D add-on. */
    public const SCREENING_MAMMOGRAM_CPTS = ['77067', '77063'];

    /** Encounter for screening mammogram for malignant neoplasm of breast. */
    public const SCREENING_MAMMOGRAM = 'Z12.31';

    /** gifford_dx.source of a screening mammogram byExam() settled. */
    public const EXAM_SOURCE = 'exam: screening mammogram';

    /** The exams a screening is called back for: diagnostic mammogram, breast ultrasound. */
    public const CALL_BACK_CPTS = ['77065', '77066', '76641', '76642'];

    /** What can ride on a call back's accession beside them: the tomosynthesis codes. */
    public const CALL_BACK_ADD_ON_CPTS = ['G0279', '77061', '77062'];

    /** Other abnormal and inconclusive findings on diagnostic imaging of breast. */
    public const CALL_BACK = 'R92.8';

    /** gifford_dx.source of a screening call back byExam() settled. */
    public const CALL_BACK_SOURCE = 'exam: screening call back';

    /** How long after the screening its additional imaging still counts as the call back. */
    public const CALL_BACK_DAYS = 90;

    /** Low-dose CT lung cancer screening. */
    public const LUNG_SCREENING_CPT = '71271';

    /** Personal history of nicotine dependence: the smoking status taken when Gifford sends none. */
    public const FORMER_SMOKER = 'Z87.891';

    public const MEDICAID = 'medicaid';
    public const MEDICARE = 'medicare';
    public const MEDICARE_ADVANTAGE = 'medicare advantage';
    /** VA Community Care: not a Medicare plan, but it follows Medicare's rules (Stephen Waite, 2026-12-07). */
    public const VA_CCN = 'va ccn';
    /** The payer classes held to the Medicare exam lists. */
    public const MEDICARE_RULES = [self::MEDICARE, self::MEDICARE_ADVANTAGE, self::VA_CCN];
    public const OTHER = 'other';

    /**
     * Which codes the accession posts with, or why a coder has to confirm.
     *
     * @param list<array{code: string, confidence: string}> $suggested in claim order
     * @param list<string> $gifford the codes Gifford sent for the visit
     * @param list<string> $invalid the suggested and Gifford codes that are not valid for coding
     * @param list<string> $cpts the accession's procedure codes
     * @param string $payerClass one of the constants, from payerClass()
     * @param string $location Gifford's location for the study
     * @param bool $followsIncompleteScreening the patient's last screening mammogram in the
     *        CALL_BACK_DAYS before was read as BI-RADS 0
     */
    public static function decide(
        array $suggested,
        array $gifford,
        array $invalid,
        array $cpts,
        string $payerClass,
        string $location,
        DxLists $lists,
        bool $followsIncompleteScreening = false,
    ): DxDecision {
        $exam = self::byExam($cpts, $gifford, $invalid, $followsIncompleteScreening);
        if ($exam !== null) {
            return $exam;
        }
        $fallback = match (true) {
            $location === self::SURGERY_LOCATION => 'film taken during surgery',
            $suggested === [] => 'no suggestion',
            $suggested[0]['confidence'] !== self::HIGH => 'first code is not high confidence',
            default => null,
        };
        if ($fallback === null) {
            $codes = array_slice(array_column($suggested, 'code'), 0, DxRepository::MAX_CODES);
            $why = self::problems($codes, $invalid, $cpts, $payerClass, $lists);

            return $why === [] ? DxDecision::suggestion($codes) : DxDecision::coder($why);
        }
        $codes = array_slice($gifford, 0, DxRepository::MAX_CODES);
        if ($codes === []) {
            return DxDecision::coder([$fallback, 'Gifford sent no diagnosis']);
        }
        $why = self::problems($codes, $invalid, $cpts, $payerClass, $lists);

        return $why === []
            ? DxDecision::gifford($codes)
            : DxDecision::coder([$fallback, ...array_map(static fn (string $w): string => "Gifford's: " . $w, $why)]);
    }

    /**
     * The codes an accession posts with because of what the exam is, with no report read
     * and no coder; null when the exam does not say. A screening mammogram (every
     * procedure code on the accession is the screening or its 3-D add-on) posts with
     * Z12.31, then the first other code Gifford sent that is valid for coding (a family
     * history, say). A screening call back (isCallBackExam() or the screening codes
     * again, after a screening read as BI-RADS 0) posts with R92.8, then the first other
     * valid code Gifford sent that is not the screening code: the procedure code, the
     * modifier and the side stay as Gifford sent them.
     *
     * @param list<string> $cpts the accession's procedure codes
     * @param list<string> $gifford the codes Gifford sent for the visit
     * @param list<string> $invalid the codes among Z12.31, R92.8 and Gifford's that are not valid for coding
     * @param bool $followsIncompleteScreening the patient's last screening mammogram in the
     *        CALL_BACK_DAYS before was read as BI-RADS 0
     */
    public static function byExam(array $cpts, array $gifford, array $invalid, bool $followsIncompleteScreening = false): ?DxDecision
    {
        // The call back first: additional views charged under the screening code are one too.
        if (
            $followsIncompleteScreening
            && (self::isCallBackExam($cpts) || self::isScreeningMammogram($cpts))
            && !in_array(self::CALL_BACK, $invalid, true)
        ) {
            // A screening code is never a call back's diagnosis.
            return DxDecision::exam(self::withSecond(self::CALL_BACK, $gifford, $invalid, [self::SCREENING_MAMMOGRAM]), self::CALL_BACK_SOURCE);
        }
        if (self::isScreeningMammogram($cpts) && !in_array(self::SCREENING_MAMMOGRAM, $invalid, true)) {
            return DxDecision::exam(self::withSecond(self::SCREENING_MAMMOGRAM, $gifford, $invalid, []), self::EXAM_SOURCE);
        }

        return null;
    }

    /**
     * The diagnoses a charge posts with, with the patient's smoking status on a low-dose CT
     * lung cancer screening. Medicare pays one only with a current cigarette smoker (F17.21-)
     * or former smoker (Z87.891) code on the line (NCD 210.14), which the report itself does
     * not state. The codes stand when they already carry one. Otherwise the first such code
     * Gifford sent for the visit is taken, wherever it sits in their list, else Z87.891, the
     * coders' code for the exam (Stephen Waite, 2026-12-21), unless another nicotine code
     * (F17.200, say) says the patient smokes now: then the codes stand. It goes second, after the first
     * code, in place of a second one: a charge takes DxRepository::MAX_CODES.
     *
     * @param list<string> $codes the codes the charge would post with, in claim order
     * @param list<string> $gifford the codes Gifford sent for the visit, in file order
     * @return list<string>
     */
    public static function withSmokingStatus(string $cpt, array $codes, array $gifford): array
    {
        if (strtoupper(trim($cpt)) !== self::LUNG_SCREENING_CPT || array_filter($codes, self::isSmokingStatus(...)) !== []) {
            return $codes;
        }
        $status = array_values(array_filter($gifford, self::isSmokingStatus(...)))[0] ?? null;
        // Another current nicotine code (F17.200, F17.290, ...) says the patient smokes now:
        // Z87.891, former smoker, would contradict it, so the codes stand for a coder to see.
        if ($status === null && array_filter([...$codes, ...$gifford], self::isOtherNicotine(...)) !== []) {
            return $codes;
        }
        $status ??= self::FORMER_SMOKER;
        if ($codes === []) {
            return [$status];
        }

        return array_slice([$codes[0], $status, ...array_slice($codes, 1)], 0, DxRepository::MAX_CODES);
    }

    /**
     * The nicotine code that keeps a low-dose CT lung cancer screening from a smoking status
     * (F17.200, say: withSmokingStatus() lets the codes stand), or null when the charge has a
     * status or is another exam. Which tobacco product it was takes a person.
     *
     * @param list<string> $codes the codes the charge would post with, after withSmokingStatus()
     * @param list<string> $gifford the codes Gifford sent for the visit
     */
    public static function unclearSmokingStatus(string $cpt, array $codes, array $gifford): ?string
    {
        if (strtoupper(trim($cpt)) !== self::LUNG_SCREENING_CPT || array_filter($codes, self::isSmokingStatus(...)) !== []) {
            return null;
        }

        return array_values(array_filter([...$codes, ...$gifford], self::isOtherNicotine(...)))[0] ?? null;
    }

    /**
     * Whether the code is a nicotine dependence code other than the cigarette ones (F17.20-,
     * F17.22-, F17.29-).
     */
    private static function isOtherNicotine(string $code): bool
    {
        $c = strtoupper(trim($code));

        return str_starts_with($c, 'F17.') && !self::isSmokingStatus($c);
    }

    /**
     * Whether the code is one NCD 210.14 takes as the smoking status: Z87.891 or a billable
     * F17.21- (cigarettes).
     */
    private static function isSmokingStatus(string $code): bool
    {
        $c = strtoupper(trim($code));

        return $c === self::FORMER_SMOKER || preg_match('/^F17\.21[0-9]$/', $c) === 1;
    }

    /**
     * Whether every procedure code on the accession is the screening mammogram or its 3-D
     * add-on.
     *
     * @param list<string> $cpts the accession's procedure codes
     */
    public static function isScreeningMammogram(array $cpts): bool
    {
        return $cpts !== [] && array_diff($cpts, self::SCREENING_MAMMOGRAM_CPTS) === [];
    }

    /**
     * Whether the accession is the kind of exam a screening is called back for: a
     * diagnostic mammogram or a breast ultrasound, with nothing else on it but the
     * tomosynthesis codes.
     *
     * @param list<string> $cpts the accession's procedure codes
     */
    public static function isCallBackExam(array $cpts): bool
    {
        return array_intersect($cpts, self::CALL_BACK_CPTS) !== []
            && array_diff($cpts, self::CALL_BACK_CPTS, self::CALL_BACK_ADD_ON_CPTS) === [];
    }

    /**
     * The exam's own code, then the first other code Gifford sent that is valid for coding.
     *
     * @param list<string> $gifford
     * @param list<string> $invalid
     * @param list<string> $never codes that do not follow this exam's own
     * @return non-empty-list<string>
     */
    private static function withSecond(string $first, array $gifford, array $invalid, array $never): array
    {
        foreach ($gifford as $code) {
            if (!in_array($code, [$first, ...$invalid, ...$never], true)) {
                return [$first, $code];
            }
        }

        return [$first];
    }

    /**
     * What the checks have against posting these codes; [] when nothing.
     *
     * @param non-empty-list<string> $codes in claim order
     * @param list<string> $invalid
     * @param list<string> $cpts
     * @return list<string>
     */
    private static function problems(array $codes, array $invalid, array $cpts, string $payerClass, DxLists $lists): array
    {
        $first = $codes[0];
        $why = [];
        $bad = array_values(array_intersect($codes, $invalid));
        if ($bad !== []) {
            $why[] = 'not valid for coding: ' . implode(', ', $bad);
        }
        if ($lists->cannotBePrimary($first)) {
            $why[] = 'first code cannot be primary';
        }
        if ($payerClass === self::MEDICAID && $lists->unspecified($first)) {
            $why[] = 'first code is unspecified (Medicaid primary)';
        }
        $examProblem = in_array($payerClass, self::MEDICARE_RULES, true) ? $lists->examProblem($cpts, $codes) : null;
        if ($examProblem !== null) {
            $why[] = $examProblem;
        }

        return $why;
    }

    /**
     * Gifford's primary payer as one of the payer classes: by the payer ID of the insurance
     * company its mnemonic is mapped to for VA Community Care (as VaCommunityCare tells it,
     * whatever Gifford's mnemonic), by the mnemonic for the rest.
     *
     * @param string $payerId the payer ID of the mapped insurance company; '' when not mapped
     */
    public static function payerClass(string $mnemonic, string $payerId = ''): string
    {
        $m = strtoupper($mnemonic);

        return match (true) {
            strtoupper(trim($payerId)) === VaCommunityCare::PAYER_ID => self::VA_CCN,
            str_starts_with($m, 'MCD') => self::MEDICAID,
            $m === 'MCR-AB' => self::MEDICARE,
            str_contains($m, 'MCR') => self::MEDICARE_ADVANTAGE,
            default => self::OTHER,
        };
    }

    /**
     * An ICD-10-CM code upper-cased with its dot (R05.9); '' when it isn't shaped like one.
     */
    public static function normalize(string $code): string
    {
        $c = preg_replace('/[^A-Z0-9]/', '', strtoupper($code)) ?? '';
        if (preg_match('/^[A-Z][0-9][0-9A-Z][0-9A-Z]{0,4}$/', $c) !== 1) {
            return '';
        }

        return strlen($c) === 3 ? $c : substr($c, 0, 3) . '.' . substr($c, 3);
    }
}
