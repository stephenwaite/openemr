<?php

/**
 * The coders' lists the diagnoses read from the reports are checked against and prompted
 * with, kept in the site's database so the coders edit them on Fees > Gifford Dx Lists.
 *
 * An exam is one Medicare coverage list: the CPT codes it is for, the diagnoses that
 * support the exam (single codes and ranges), and the coders' notes, which go to the model
 * with each request for the exam. The lists file the suggestion runs read (the one
 * gifford-dx-lists.py wrote from the coders' workbook) is loaded once with import() and
 * written back out with export(); its other parts (VT Medicaid's two lists, the quick-pick
 * list) are kept as they were loaded.
 *
 * Codes are stored without the dot, as the lists file has them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Dx;

use OpenEMR\Common\Database\QueryUtils;

final readonly class ExamLists
{
    /** The parts of the lists file kept as loaded. */
    public const PARTS = ['not_primary', 'unspecified', 'quick_pick'];

    private const NAME_MAX = 64;
    private const NOTE_MAX = 500;

    /**
     * The exams, in the order they were added.
     *
     * @return list<array{id: int, name: string, cpts: list<string>, codes: int, ranges: int, notes: int}>
     */
    public function exams(): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT e.`id`, e.`name`, e.`cpts`,'
            . " (SELECT COUNT(*) FROM `gifford_dx_exam_code` AS c WHERE c.`exam_id` = e.`id` AND c.`code_to` = '') AS `codes`,"
            . " (SELECT COUNT(*) FROM `gifford_dx_exam_code` AS c WHERE c.`exam_id` = e.`id` AND c.`code_to` <> '') AS `ranges`,"
            . ' (SELECT COUNT(*) FROM `gifford_dx_exam_note` AS n WHERE n.`exam_id` = e.`id`) AS `notes`'
            . ' FROM `gifford_dx_exam` AS e ORDER BY e.`id`'
        );
        $exams = [];
        foreach ($rows as $row) {
            $exams[] = [
                'id' => self::int($row['id'] ?? null),
                'name' => self::text($row['name'] ?? null),
                'cpts' => self::splitCpts(self::text($row['cpts'] ?? null)),
                'codes' => self::int($row['codes'] ?? null),
                'ranges' => self::int($row['ranges'] ?? null),
                'notes' => self::int($row['notes'] ?? null),
            ];
        }

        return $exams;
    }

    /**
     * One exam with its codes, ranges and notes; null when there is none with that id.
     *
     * @return ?array{id: int, name: string, cpts: list<string>, codes: list<array{id: int, code: string, conditional: bool}>, ranges: list<array{id: int, from: string, to: string}>, notes: list<array{id: int, note: string}>}
     */
    public function exam(int $id): ?array
    {
        $exam = QueryUtils::querySingleRow('SELECT `id`, `name`, `cpts` FROM `gifford_dx_exam` WHERE `id` = ?', [$id]);
        if (!is_array($exam)) {
            return null;
        }
        $codes = [];
        $ranges = [];
        foreach (QueryUtils::fetchRecords('SELECT `id`, `code`, `code_to`, `conditional` FROM `gifford_dx_exam_code` WHERE `exam_id` = ? ORDER BY `id`', [$id]) as $row) {
            $to = self::text($row['code_to'] ?? null);
            if ($to === '') {
                $codes[] = ['id' => self::int($row['id'] ?? null), 'code' => self::dotted(self::text($row['code'] ?? null)), 'conditional' => self::int($row['conditional'] ?? null) === 1];
            } else {
                $ranges[] = ['id' => self::int($row['id'] ?? null), 'from' => self::dotted(self::text($row['code'] ?? null)), 'to' => self::dotted($to)];
            }
        }
        $notes = [];
        foreach (QueryUtils::fetchRecords('SELECT `id`, `note` FROM `gifford_dx_exam_note` WHERE `exam_id` = ? ORDER BY `id`', [$id]) as $row) {
            $notes[] = ['id' => self::int($row['id'] ?? null), 'note' => self::text($row['note'] ?? null)];
        }

        return [
            'id' => $id,
            'name' => self::text($exam['name'] ?? null),
            'cpts' => self::splitCpts(self::text($exam['cpts'] ?? null)),
            'codes' => $codes,
            'ranges' => $ranges,
            'notes' => $notes,
        ];
    }

    /**
     * Add an exam. A CPT code belongs to one exam: the suggestion run takes the first list
     * it finds for a charge's code.
     *
     * @return array{?int, list<string>} the new exam's id, or null and what is wrong
     */
    public function addExam(string $name, string $cpts, int $userId, \DateTimeImmutable $at): array
    {
        $name = trim($name);
        [$list, $errors] = $this->checkCpts($cpts, 0);
        if ($name === '' || strlen($name) > self::NAME_MAX) {
            $errors[] = sprintf('give the exam a name of at most %d characters', self::NAME_MAX);
        } elseif (QueryUtils::fetchSingleValue('SELECT `id` FROM `gifford_dx_exam` WHERE `name` = ?', 'id', [$name]) !== null) {
            $errors[] = 'there is an exam with that name already';
        }
        if ($errors !== []) {
            return [null, $errors];
        }
        $id = QueryUtils::sqlInsert(
            'INSERT INTO `gifford_dx_exam` (`name`, `cpts`, `updated_by`, `updated_at`) VALUES (?, ?, ?, ?)',
            [$name, implode(',', $list), $userId, $at->format('Y-m-d H:i:s')]
        );

        return [$id, []];
    }

    /**
     * Change the CPT codes an exam's list is for.
     *
     * @return list<string> what is wrong; [] when saved
     */
    public function setCpts(int $examId, string $cpts, int $userId, \DateTimeImmutable $at): array
    {
        [$list, $errors] = $this->checkCpts($cpts, $examId);
        if ($errors !== []) {
            return $errors;
        }
        QueryUtils::sqlStatementThrowException(
            'UPDATE `gifford_dx_exam` SET `cpts` = ?, `updated_by` = ?, `updated_at` = ? WHERE `id` = ?',
            [implode(',', $list), $userId, $at->format('Y-m-d H:i:s'), $examId]
        );

        return [];
    }

    /**
     * Add diagnoses to an exam's list: codes separated by spaces or commas, and ranges
     * written "E24.2 - E24.4" or "E24.2-E24.4". Nothing is added when any of it is wrong.
     *
     * @param list<string> $invalid the codes among them that are not valid for coding (DxRepository::invalidCodes()); a range's ends are not checked
     * @return array{int, list<string>} how many were added (those already there are not counted), and what is wrong
     */
    public function addCodes(int $examId, string $entered, bool $conditional, int $userId, \DateTimeImmutable $at, array $invalid = []): array
    {
        [$codes, $ranges, $errors] = self::parseCodes($entered);
        foreach ($codes as $code) {
            if (in_array(self::dotted($code), $invalid, true)) {
                $errors[] = self::dotted($code) . ' is not a code valid for billing';
            }
        }
        if ($codes === [] && $ranges === [] && $errors === []) {
            $errors[] = 'enter a diagnosis code';
        }
        if ($errors !== [] || $this->exam($examId) === null) {
            return [0, $errors === [] ? ['that exam is not on file'] : $errors];
        }
        $added = 0;
        $when = $at->format('Y-m-d H:i:s');
        foreach ([...array_map(static fn (string $c): array => [$c, ''], $codes), ...$ranges] as [$from, $to]) {
            $there = QueryUtils::fetchSingleValue(
                'SELECT `id` FROM `gifford_dx_exam_code` WHERE `exam_id` = ? AND `code` = ? AND `code_to` = ?',
                'id',
                [$examId, $from, $to]
            );
            if ($there !== null) {
                continue;
            }
            QueryUtils::sqlInsert(
                'INSERT INTO `gifford_dx_exam_code` (`exam_id`, `code`, `code_to`, `conditional`, `added_by`, `added_at`) VALUES (?, ?, ?, ?, ?, ?)',
                [$examId, $from, $to, $conditional ? 1 : 0, $userId, $when]
            );
            $added++;
        }

        return [$added, []];
    }

    /**
     * The codes of what was entered that are single codes, with the dot: what
     * DxRepository::invalidCodes() is asked about before addCodes().
     *
     * @return list<string>
     */
    public static function singleCodes(string $entered): array
    {
        return array_map(self::dotted(...), self::parseCodes($entered)[0]);
    }

    public function removeCode(int $examId, int $codeId): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `gifford_dx_exam_code` WHERE `id` = ? AND `exam_id` = ?', [$codeId, $examId]);
    }

    /**
     * @return list<string> what is wrong; [] when added
     */
    public function addNote(int $examId, string $note, int $userId, \DateTimeImmutable $at): array
    {
        $note = trim(preg_replace('/\s+/', ' ', $note) ?? '');
        if ($note === '' || strlen($note) > self::NOTE_MAX) {
            return [sprintf('write a note of at most %d characters', self::NOTE_MAX)];
        }
        if ($this->exam($examId) === null) {
            return ['that exam is not on file'];
        }
        QueryUtils::sqlInsert(
            'INSERT INTO `gifford_dx_exam_note` (`exam_id`, `note`, `added_by`, `added_at`) VALUES (?, ?, ?, ?)',
            [$examId, $note, $userId, $at->format('Y-m-d H:i:s')]
        );

        return [];
    }

    public function removeNote(int $examId, int $noteId): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `gifford_dx_exam_note` WHERE `id` = ? AND `exam_id` = ?', [$noteId, $examId]);
    }

    /**
     * Load a lists file (decoded). The exams are loaded when there are none on file, or
     * all replaced when asked; the other parts are always replaced by the file's.
     *
     * @param array<array-key, mixed> $data
     * @return array{exams: int, codes: int, notes: int, parts: list<string>, kept: bool} kept: the exams on file were left as they are
     */
    public function import(array $data, bool $replaceExams, string $source, int $userId, \DateTimeImmutable $at): array
    {
        $when = $at->format('Y-m-d H:i:s');
        $result = ['exams' => 0, 'codes' => 0, 'notes' => 0, 'parts' => [], 'kept' => false];
        QueryUtils::inTransaction(function () use ($data, $replaceExams, $source, $userId, $when, &$result): void {
            foreach (self::PARTS as $part) {
                if (!is_array($data[$part] ?? null)) {
                    continue;
                }
                QueryUtils::sqlStatementThrowException(
                    'INSERT INTO `gifford_dx_list_part` (`name`, `json`, `source`, `loaded_at`) VALUES (?, ?, ?, ?)'
                    . ' ON DUPLICATE KEY UPDATE `json` = VALUES(`json`), `source` = VALUES(`source`), `loaded_at` = VALUES(`loaded_at`)',
                    [$part, json_encode($data[$part], JSON_THROW_ON_ERROR), $source, $when]
                );
                $result['parts'][] = $part;
            }
            $onFile = self::int(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM `gifford_dx_exam`', 'n'));
            if ($onFile > 0 && !$replaceExams) {
                $result['kept'] = true;
                return;
            }
            foreach (['gifford_dx_exam_note', 'gifford_dx_exam_code', 'gifford_dx_exam'] as $table) {
                QueryUtils::sqlStatementThrowException('DELETE FROM `' . $table . '`');
            }
            foreach (is_array($data['exams'] ?? null) ? $data['exams'] : [] as $exam) {
                if (!is_array($exam) || !is_string($exam['name'] ?? null)) {
                    continue;
                }
                $cpts = array_values(array_filter(array_map(self::text(...), is_array($exam['cpts'] ?? null) ? $exam['cpts'] : []), static fn (string $c): bool => $c !== ''));
                $examId = QueryUtils::sqlInsert(
                    'INSERT INTO `gifford_dx_exam` (`name`, `cpts`, `updated_by`, `updated_at`) VALUES (?, ?, ?, ?)',
                    [$exam['name'], implode(',', $cpts), $userId, $when]
                );
                $result['exams']++;
                $conditional = array_map(self::text(...), is_array($exam['conditional'] ?? null) ? $exam['conditional'] : []);
                $rows = [];
                foreach (is_array($exam['codes'] ?? null) ? $exam['codes'] : [] as $code) {
                    $code = self::text($code);
                    if ($code !== '') {
                        $rows[$code . '|'] = [$code, '', in_array($code, $conditional, true) ? 1 : 0];
                    }
                }
                foreach (is_array($exam['ranges'] ?? null) ? $exam['ranges'] : [] as $range) {
                    $from = is_array($range) ? self::text($range[0] ?? null) : '';
                    $to = is_array($range) ? self::text($range[1] ?? null) : '';
                    if ($from !== '' && $to !== '') {
                        $rows[$from . '|' . $to] = [$from, $to, 0];
                    }
                }
                foreach ($rows as [$from, $to, $flag]) {
                    QueryUtils::sqlInsert(
                        'INSERT INTO `gifford_dx_exam_code` (`exam_id`, `code`, `code_to`, `conditional`, `added_by`, `added_at`) VALUES (?, ?, ?, ?, ?, ?)',
                        [$examId, $from, $to, $flag, $userId, $when]
                    );
                    $result['codes']++;
                }
                foreach (is_array($exam['notes'] ?? null) ? $exam['notes'] : [] as $note) {
                    $note = self::text($note);
                    if ($note !== '') {
                        QueryUtils::sqlInsert(
                            'INSERT INTO `gifford_dx_exam_note` (`exam_id`, `note`, `added_by`, `added_at`) VALUES (?, ?, ?, ?)',
                            [$examId, substr($note, 0, self::NOTE_MAX), $userId, $when]
                        );
                        $result['notes']++;
                    }
                }
            }
        });

        return $result;
    }

    /**
     * The lists file as the suggestion runs read it: the parts as loaded, and the exams as
     * they are on file now. Null when a part was never loaded (run the import first).
     *
     * @return ?array<string, mixed>
     */
    public function export(\DateTimeImmutable $at): ?array
    {
        $out = ['source' => 'Fees > Gifford Dx Lists', 'made' => $at->format('Y-m-d')];
        foreach (self::PARTS as $part) {
            $json = QueryUtils::fetchSingleValue('SELECT `json` FROM `gifford_dx_list_part` WHERE `name` = ?', 'json', [$part]);
            $decoded = is_string($json) ? json_decode($json, true) : null;
            if (!is_array($decoded)) {
                return null;
            }
            $out[$part] = $decoded;
        }
        $exams = [];
        foreach ($this->exams() as $summary) {
            $exam = $this->exam($summary['id']);
            if ($exam === null) {
                continue;
            }
            $plain = static fn (string $code): string => str_replace('.', '', $code);
            $exams[] = [
                'name' => $exam['name'],
                'cpts' => $exam['cpts'],
                'codes' => array_map(static fn (array $c): string => $plain($c['code']), $exam['codes']),
                'ranges' => array_map(static fn (array $r): array => [$plain($r['from']), $plain($r['to'])], $exam['ranges']),
                'conditional' => array_values(array_map(
                    static fn (array $c): string => $plain($c['code']),
                    array_filter($exam['codes'], static fn (array $c): bool => $c['conditional'])
                )),
                'notes' => array_column($exam['notes'], 'note'),
            ];
        }
        $out['exams'] = $exams;

        return $out;
    }

    /**
     * @return array{list<string>, list<string>} the CPT codes, and what is wrong with them
     */
    private function checkCpts(string $entered, int $examId): array
    {
        $list = self::splitCpts($entered);
        $errors = [];
        if ($list === []) {
            $errors[] = 'give at least one CPT code';
        }
        foreach ($list as $cpt) {
            if (preg_match('/^[0-9A-Z]{5}$/', $cpt) !== 1) {
                $errors[] = $cpt . ' is not a CPT or HCPCS code';
            }
        }
        if (strlen(implode(',', $list)) > 255) {
            $errors[] = 'that is more CPT codes than one exam holds';
        }
        foreach ($this->exams() as $other) {
            $shared = array_intersect($list, $other['cpts']);
            if ($other['id'] !== $examId && $shared !== []) {
                $errors[] = sprintf('%s is on the exam %s already', implode(', ', $shared), $other['name']);
            }
        }

        return [$list, $errors];
    }

    /**
     * @return array{list<string>, list<array{string, string}>, list<string>} codes and ranges without the dot, and what is wrong
     */
    private static function parseCodes(string $entered): array
    {
        $codes = [];
        $ranges = [];
        $errors = [];
        // A range may be written with blanks around its hyphen: close them up first.
        $text = preg_replace('/\s*-\s*/', '-', strtoupper(trim($entered))) ?? '';
        foreach (preg_split('/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $ends = explode('-', $part);
            $plain = array_map(static fn (string $end): string => str_replace('.', '', DxRule::normalize($end)), $ends);
            if (in_array('', $plain, true) || count($ends) > 2) {
                $errors[] = $part . ' is not an ICD-10 code or a range of two';
            } elseif (count($plain) === 1) {
                $codes[$plain[0]] = $plain[0];
            } elseif (strcmp($plain[0], $plain[1]) > 0) {
                $errors[] = $part . ': the range runs backwards';
            } else {
                $ranges[$plain[0] . '|' . $plain[1]] = [$plain[0], $plain[1]];
            }
        }

        return [array_values($codes), array_values($ranges), $errors];
    }

    /**
     * @return list<string>
     */
    private static function splitCpts(string $cpts): array
    {
        return array_values(array_unique(preg_split('/[\s,;]+/', strtoupper(trim($cpts)), -1, PREG_SPLIT_NO_EMPTY) ?: []));
    }

    private static function dotted(string $plain): string
    {
        return strlen($plain) <= 3 ? $plain : substr($plain, 0, 3) . '.' . substr($plain, 3);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
