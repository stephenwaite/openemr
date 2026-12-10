<?php

/**
 * The coders' workbook lists the diagnosis rule checks a suggestion against.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Dx;

/**
 * Read from the JSON file gifford-dx-lists.py writes from RadiologyDiags.ods: VT Medicaid's
 * cannot-be-primary and unspecified codes, and the Medicare LCD diagnoses for each exam the
 * workbook covers. Codes in the file have no dot.
 */
final readonly class DxLists
{
    /**
     * @param array<string, true> $notPrimary
     * @param array<string, true> $unspecified
     * @param array<string, array{name: string, codes: array<string, true>, ranges: list<array{string, string}>, only: array<string, list<string>>, requires: list<string>, oneOf: list<string>, notEnforced: bool}> $exams by CPT code
     */
    private function __construct(
        private array $notPrimary,
        private array $unspecified,
        private array $exams,
    ) {
    }

    /**
     * @throws \InvalidArgumentException when the file isn't a lists file
     */
    public static function fromFile(string $path): self
    {
        $json = is_file($path) ? file_get_contents($path) : false;
        $data = $json === false ? null : json_decode($json, true);
        if (!is_array($data) || !is_array($data['not_primary'] ?? null) || !is_array($data['unspecified'] ?? null) || !is_array($data['exams'] ?? null)) {
            throw new \InvalidArgumentException($path . ' is not a lists file from gifford-dx-lists.py');
        }

        return self::fromArray($data);
    }

    /**
     * @param array<array-key, mixed> $data the decoded file
     */
    public static function fromArray(array $data): self
    {
        $set = static function (mixed $codes): array {
            $found = [];
            foreach (is_array($codes) ? $codes : [] as $code) {
                if (is_string($code) && $code !== '') {
                    $found[$code] = true;
                }
            }
            return $found;
        };
        $exams = [];
        foreach (is_array($data['exams'] ?? null) ? $data['exams'] : [] as $exam) {
            if (!is_array($exam)) {
                continue;
            }
            $ranges = [];
            foreach (is_array($exam['ranges'] ?? null) ? $exam['ranges'] : [] as $range) {
                if (is_array($range) && is_string($range[0] ?? null) && is_string($range[1] ?? null)) {
                    $ranges[] = [$range[0], $range[1]];
                }
            }
            $only = [];
            foreach (is_array($exam['only'] ?? null) ? $exam['only'] : [] as $key => $limit) {
                if (is_array($limit)) {
                    $only[(string) $key] = array_values(array_map(static fn (mixed $c): string => is_string($c) || is_int($c) ? (string) $c : '', $limit));
                }
            }
            $entry = [
                'name' => is_string($exam['name'] ?? null) ? $exam['name'] : '',
                'codes' => $set($exam['codes'] ?? null),
                'ranges' => $ranges,
                'only' => $only,
                'requires' => array_keys($set($exam['requires'] ?? null)),
                'oneOf' => array_keys($set($exam['requires_one_of'] ?? null)),
                'notEnforced' => ($exam['not_enforced'] ?? false) === true,
            ];
            foreach (is_array($exam['cpts'] ?? null) ? $exam['cpts'] : [] as $cpt) {
                if (is_string($cpt) || is_int($cpt)) {
                    $exams['c' . $cpt] ??= $entry;
                }
            }
        }

        return new self($set($data['not_primary'] ?? null), $set($data['unspecified'] ?? null), $exams);
    }

    public function cannotBePrimary(string $code): bool
    {
        return isset($this->notPrimary[str_replace('.', '', $code)]);
    }

    public function unspecified(string $code): bool
    {
        return isset($this->unspecified[str_replace('.', '', $code)]);
    }

    /**
     * Whether the codes meet the Medicare list of the first of these exams it has: null when
     * it has none of them.
     *
     * @param list<string> $cpts
     * @param list<string> $codes
     */
    public function supportsExam(array $cpts, array $codes): ?bool
    {
        $problem = $this->examProblem($cpts, $codes);

        return $problem === null ? ($this->examFor($cpts) === null ? null : true) : false;
    }

    /**
     * What the codes lack for the Medicare list of the first of these exams it has; null
     * when nothing, or when it has none of them. A code supports the exam when it is on the
     * list (a range "E24.2 - E24.4" takes every code from the first through any code under
     * the last) for the charge's CPT code: a code can be limited to some of the exam's CPT
     * codes. The charge also needs every code the exam requires, and one of those it
     * requires one of.
     *
     * @param list<string> $cpts
     * @param list<string> $codes
     */
    public function examProblem(array $cpts, array $codes): ?string
    {
        $found = $this->examFor($cpts);
        if ($found === null) {
            return null;
        }
        [$cpt, $exam] = $found;
        $plain = array_map(static fn (string $c): string => str_replace('.', '', $c), $codes);
        $listed = false;
        $limited = [];
        foreach ($plain as $c) {
            $key = isset($exam['codes'][$c]) ? $c : null;
            foreach ($exam['ranges'] as [$low, $high]) {
                if ($key === null && strcmp($low, $c) <= 0 && (strcmp($c, $high) <= 0 || str_starts_with($c, $high))) {
                    $key = $low . '-' . $high;
                }
            }
            if ($key === null) {
                continue;
            }
            $only = $exam['only'][$key] ?? [];
            if ($only === [] || in_array($cpt, $only, true)) {
                $listed = true;
            } else {
                $limited[] = self::dotted($c) . ' (' . implode(', ', $only) . ' only)';
            }
        }
        if (!$listed) {
            return $limited === []
                ? 'no code on the Medicare list for the exam'
                : sprintf('no code on the Medicare list for %s: %s', $cpt, implode(', ', $limited));
        }
        $missing = array_values(array_diff($exam['requires'], $plain));
        if ($missing !== []) {
            return sprintf('the Medicare list for %s requires %s', $cpt, implode(', ', array_map(self::dotted(...), $missing)));
        }
        if ($exam['oneOf'] !== [] && array_intersect($exam['oneOf'], $plain) === []) {
            return sprintf('the Medicare list for %s requires one of %s', $cpt, implode(', ', array_map(self::dotted(...), $exam['oneOf'])));
        }

        return null;
    }

    /**
     * The first of these CPT codes that has an exam, with the exam. An exam marked not
     * enforced (Medicare pays without its list) is passed over: it holds no charge.
     *
     * @param list<string> $cpts
     * @return ?array{string, array{name: string, codes: array<string, true>, ranges: list<array{string, string}>, only: array<string, list<string>>, requires: list<string>, oneOf: list<string>, notEnforced: bool}}
     */
    private function examFor(array $cpts): ?array
    {
        foreach ($cpts as $cpt) {
            $exam = $this->exams['c' . $cpt] ?? null;
            if ($exam !== null && !$exam['notEnforced']) {
                return [(string) $cpt, $exam];
            }
        }

        return null;
    }

    private static function dotted(string $plain): string
    {
        return strlen($plain) <= 3 ? $plain : substr($plain, 0, 3) . '.' . substr($plain, 3);
    }
}
