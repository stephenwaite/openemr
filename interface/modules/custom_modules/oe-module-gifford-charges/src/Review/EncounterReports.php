<?php

/**
 * The radiology reports Gifford sent for a posted encounter's charges.
 *
 * A report is saved with its charge line (raw_json) and nowhere else, so this is how a
 * biller reads or prints the report of a claim that is already posted.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Review;

use OpenEMR\Common\Database\QueryUtils;

final readonly class EncounterReports
{
    private const COLUMNS = '`mrn`, `accession`, `date_of_service`, `code`, `pid`, `encounter`, `raw_json`';

    /**
     * The encounter's accessions that came with a report, in the order their charges were sent.
     *
     * @return list<EncounterReport>
     */
    public function forEncounter(int $pid, int $encounter): array
    {
        $posted = QueryUtils::fetchRecords(
            'SELECT `mrn`, `accession` FROM `gifford_charge_line` WHERE `pid` = ? AND `encounter` = ?',
            [$pid, $encounter]
        );
        if ($posted === []) {
            return [];
        }
        $mrns = self::distinct($posted, 'mrn');
        $accessions = self::distinct($posted, 'accession');
        $where = '(`pid` = ? AND `encounter` = ?)';
        $binds = [$pid, $encounter];
        if ($mrns !== [] && $accessions !== []) {
            // A later file can send an accession again with a changed report: that line is not posted.
            $where .= ' OR (`mrn` IN (' . self::marks($mrns) . ') AND `accession` IN (' . self::marks($accessions) . '))';
            $binds = [...$binds, ...$mrns, ...$accessions];
        }

        return self::build(
            QueryUtils::fetchRecords(
                'SELECT ' . self::COLUMNS . ' FROM `gifford_charge_line` WHERE ' . $where . ' ORDER BY `batch_id`, `line_number`',
                $binds
            ),
            $pid,
            $encounter
        );
    }

    /**
     * Who and when the encounter is, for the head of the printed report; null when the
     * patient has no such encounter.
     *
     * @return ?array{name: string, dob: string, mrn: string, encounterDate: string}
     */
    public function patient(int $pid, int $encounter): ?array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT p.`fname`, p.`mname`, p.`lname`, p.`DOB`, p.`pubpid`, e.`date` FROM `form_encounter` AS e'
            . ' JOIN `patient_data` AS p ON p.`pid` = e.`pid` WHERE e.`pid` = ? AND e.`encounter` = ?',
            [$pid, $encounter]
        );
        if ($rows === []) {
            return null;
        }
        $row = $rows[0];
        $given = trim(self::text($row['fname'] ?? null) . ' ' . self::text($row['mname'] ?? null));

        return [
            'name' => trim(self::text($row['lname'] ?? null) . ', ' . $given, ', '),
            'dob' => self::text($row['DOB'] ?? null),
            'mrn' => self::text($row['pubpid'] ?? null),
            'encounterDate' => substr(self::text($row['date'] ?? null), 0, 10),
        ];
    }

    /**
     * The reports in charge lines read oldest file first: one entry per accession posted to
     * the encounter, with each different report sent for it.
     *
     * @param list<array<mixed>> $rows gifford_charge_line rows
     * @return list<EncounterReport>
     */
    public static function build(array $rows, int $pid, int $encounter): array
    {
        /** @var array<string, array{accession: string, dateOfService: string, codes: list<string>, radiologist: string, npi: string, referrer: string, referrerNpi: string, posted: bool, reports: array<string, ReportView>}> $found */
        $found = [];
        foreach ($rows as $row) {
            $accession = self::text($row['accession'] ?? null);
            $raw = self::raw($row['raw_json'] ?? null);
            $key = 'a' . $accession;
            $found[$key] ??= ['accession' => $accession, 'dateOfService' => '', 'codes' => [], 'radiologist' => '', 'npi' => '', 'referrer' => '', 'referrerNpi' => '', 'posted' => false, 'reports' => []];
            if (self::int($row['pid'] ?? null) === $pid && self::int($row['encounter'] ?? null) === $encounter) {
                $found[$key]['posted'] = true;
                $code = self::text($row['code'] ?? null);
                if ($code !== '' && !in_array($code, $found[$key]['codes'], true)) {
                    $found[$key]['codes'][] = $code;
                }
                if ($found[$key]['dateOfService'] === '') {
                    $found[$key]['dateOfService'] = self::text($row['date_of_service'] ?? null);
                }
                if ($found[$key]['radiologist'] === '' && $found[$key]['npi'] === '') {
                    $found[$key]['radiologist'] = trim($raw['prov_rend_name'] ?? '');
                    $found[$key]['npi'] = trim($raw['prov_rend_npi'] ?? '');
                }
                if ($found[$key]['referrer'] === '' && $found[$key]['referrerNpi'] === '') {
                    $found[$key]['referrer'] = trim($raw['prov_ref_name'] ?? '');
                    $found[$key]['referrerNpi'] = trim($raw['prov_ref_npi'] ?? '');
                }
            }
            $report = ReportView::fromRaw($raw);
            if ($report !== null) {
                $found[$key]['reports'][sha1($report->status . "\n" . $report->signed . "\n" . $report->text)] ??= $report;
            }
        }

        $reports = [];
        foreach ($found as $accession) {
            $versions = array_values($accession['reports']);
            if (!$accession['posted'] || $versions === []) {
                continue;
            }
            $reports[] = new EncounterReport(
                $accession['accession'],
                $accession['dateOfService'],
                $accession['codes'],
                $accession['radiologist'],
                $accession['npi'],
                $versions,
                $accession['referrer'],
                $accession['referrerNpi'],
            );
        }

        return $reports;
    }

    /**
     * @param list<array<mixed>> $rows
     * @return list<string> the column's values that are not empty, each once
     */
    private static function distinct(array $rows, string $column): array
    {
        $values = [];
        foreach ($rows as $row) {
            $value = self::text($row[$column] ?? null);
            if ($value !== '' && !in_array($value, $values, true)) {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * @param non-empty-list<string> $values
     */
    private static function marks(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    /**
     * @return array<string, string>
     */
    private static function raw(mixed $json): array
    {
        $decoded = json_decode(self::text($json), true);
        $values = [];
        foreach (is_array($decoded) ? $decoded : [] as $column => $value) {
            if (is_string($column) && is_string($value)) {
                $values[$column] = $value;
            }
        }

        return $values;
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value) => (string) $value,
            default => '',
        };
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
