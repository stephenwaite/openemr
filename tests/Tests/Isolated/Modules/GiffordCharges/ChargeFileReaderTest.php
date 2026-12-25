<?php

/**
 * Isolated tests for reading Gifford charge files (.xlsx, .csv and .txt).
 *
 * The files are generated here from made-up rows shaped like Gifford's sample,
 * so no file from Gifford is kept in the repository.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\GiffordCharges;

require_once __DIR__ . '/autoload.php';

use Cmsvt\OpenEMR\Modules\GiffordCharges\Reader\ChargeFileException;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Reader\ChargeFileReader;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ChargeFileReaderTest extends TestCase
{
    private const TEXT_HEADER = "chg_cpt\tencounter_num\tpat_mrn\tpat_last\tpat_first\tpat_dob\tpat_sex\tenc_dx_codes\tprov_rend_npi\tchg_dos\tchg_units\tchg_accession\tchg_location";

    private const TEXT_ROW = "71046\tGH0000000006\tMR0000000006\tTestpatient\tDee\t03/25/1964\tF\tR05.9\t1234567893\t08/25/2026\t1\tA0000000006\tGMC.XRAY";

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    #[Test]
    public function xlsxRowsAreKeyedByColumnWithNumbersAsPlainText(): void
    {
        $path = $this->xlsx([
            // Header in mixed case and a different order than Gifford's.
            ['Pat_MRN', 'encounter_num', 'pat_last', 'pat_first', 'pat_dob', 'pat_sex', 'pat_zip', 'enc_dx_codes', 'prov_rend_npi', 'chg_dos', 'chg_cpt', 'chg_units', 'chg_accession', 'chg_location'],
            // pat_dob as an Excel serial number cell, the zip as text with its leading zero.
            ['MR0000000001', 'GH0000000001', 'Testpatient', 'Ann', 25917, 'F', '05675', 'R42', 1234567893, '08/20/2026', '93005', 1, 'A0000000001', 'GHC.TEST'],
            [null, null, null, null, null, null, null, null, null, null, null, null, null, null],
            ['MR0000000002', 'GH0000000002', 'Testpatient', 'Bo', '10/18/1969', 'M', '05452', 'I10', 1234567893, '08/28/2026', '93005', 2, 'A0000000002', 'GHC.TEST'],
        ]);

        $rows = (new ChargeFileReader())->read($path);

        $this->assertCount(2, $rows, 'the blank row is skipped');
        $this->assertSame(2, $rows[0]->line);
        $this->assertSame(4, $rows[1]->line);
        $this->assertSame('MR0000000001', $rows[0]->get('pat_mrn'));
        $this->assertSame('25917', $rows[0]->get('pat_dob'));
        $this->assertSame('05675', $rows[0]->get('pat_zip'));
        $this->assertSame('1234567893', $rows[0]->get('prov_rend_npi'));
        $this->assertSame('2', $rows[1]->get('chg_units'));
        $this->assertFalse($rows[0]->has('chg_pos'));
        $this->assertSame('', $rows[0]->get('chg_pos'));
    }

    #[Test]
    public function csvRowsAreReadTheSameWay(): void
    {
        $path = $this->csv(implode("\n", [
            'encounter_num,pat_mrn,pat_last,pat_first,pat_dob,pat_sex,enc_dx_codes,prov_rend_npi,chg_dos,chg_cpt,chg_units,chg_accession,chg_location,chg_pos',
            'GH0000000003,MR0000000003,Testpatient,Cy,03/25/1964,M,"I10,R55",1234567893,08/25/2026,93005,1,A0000000003,GHC.TEST, 22 ',
        ]));

        $rows = (new ChargeFileReader())->read($path);

        $this->assertCount(1, $rows);
        $this->assertSame('I10,R55', $rows[0]->get('enc_dx_codes'));
        $this->assertSame('22', $rows[0]->get('chg_pos'), 'values are trimmed');
    }

    #[Test]
    public function aFileMissingRequiredColumnsIsRejected(): void
    {
        $path = $this->csv("encounter_num,pat_mrn\nGH1,MR1\n");

        $this->expectException(ChargeFileException::class);
        $this->expectExceptionMessage('missing columns: pat_last');
        (new ChargeFileReader())->read($path);
    }

    #[Test]
    public function otherFileTypesAreRejected(): void
    {
        $path = $this->tempFile('pdf', 'encounter_num');

        $this->expectException(ChargeFileException::class);
        $this->expectExceptionMessage('.xlsx, .csv or .txt');
        (new ChargeFileReader())->read($path);
    }

    #[Test]
    public function giffordsHeaderlessUtf16ExportIsReadInTheSampleLayout(): void
    {
        $first = $this->sampleRow(['pat_mrn' => 'MR0000000004', 'chg_cpt' => '73030', 'chg_mod1' => 'RT', 'chg_comment' => '2" lesion, recheck']);
        $second = $this->sampleRow(['pat_mrn' => 'MR0000000005', 'chg_cpt' => '77067']);
        $text = implode("\t", $first) . "\r\n\r\n" . implode("\t", $second) . "\r\n";
        $path = $this->tempFile('txt', "\xFF\xFE" . mb_convert_encoding($text, 'UTF-16LE', 'UTF-8'));

        $rows = (new ChargeFileReader())->read($path);

        $this->assertCount(2, $rows, 'the blank line is skipped');
        $this->assertSame([1, 3], [$rows[0]->line, $rows[1]->line], 'without a header the first row is line 1');
        $this->assertSame('MR0000000004', $rows[0]->get('pat_mrn'));
        $this->assertSame('RT', $rows[0]->get('chg_mod1'));
        $this->assertSame('2" lesion, recheck', $rows[0]->get('chg_comment'), 'quotes and commas are part of a tab-separated value');
        $this->assertSame('77067', $rows[1]->get('chg_cpt'));
        $this->assertSame('18', $rows[1]->get('ins3_relate'), 'the last column');
    }

    #[Test]
    public function aTabSeparatedTextFileWithAHeaderIsReadByName(): void
    {
        $path = $this->tempFile('txt', "\xEF\xBB\xBF" . implode("\n", [
            "chg_cpt\tencounter_num\tpat_mrn\tpat_last\tpat_first\tpat_dob\tpat_sex\tenc_dx_codes\tprov_rend_npi\tchg_dos\tchg_units\tchg_accession\tchg_location",
            "71046\tGH0000000006\tMR0000000006\tTestpatient\tDee\t03/25/1964\tF\tR05.9\t1234567893\t08/25/2026\t1\tA0000000006\tGMC.XRAY",
        ]));

        $rows = (new ChargeFileReader())->read($path);

        $this->assertCount(1, $rows);
        $this->assertSame(2, $rows[0]->line);
        $this->assertSame('71046', $rows[0]->get('chg_cpt'));
        $this->assertSame('GMC.XRAY', $rows[0]->get('chg_location'));
    }

    #[Test]
    public function aFieldAfterTheHeadersLastColumnOnEveryRowIsTheUniqueId(): void
    {
        // The 2026-11-25 file: the header names 116 columns, every row has 117 fields.
        $path = $this->tempFile('txt', "\xEF\xBB\xBF" . implode("\r\n", [
            self::TEXT_HEADER,
            self::TEXT_ROW . "\tGMC.RA1-B20261125123107001.1.00001@001",
            '',
            self::TEXT_ROW . "\tGMC.RA1-B20261125123107001.12.00002@001",
        ]) . "\r\n");

        $rows = (new ChargeFileReader())->read($path);

        $this->assertCount(2, $rows);
        $this->assertSame('GMC.RA1-B20261125123107001.1.00001@001', $rows[0]->get(ChargeFileReader::UNIQUE_ID_COLUMN));
        $this->assertSame('GMC.RA1-B20261125123107001.12.00002@001', $rows[1]->get(ChargeFileReader::UNIQUE_ID_COLUMN));
        $this->assertSame(4, $rows[1]->line, 'the blank line is counted');
        $this->assertSame('GMC.XRAY', $rows[0]->get('chg_location'), 'the named columns are where they were');
    }

    #[Test]
    public function aNamedUniqueIdColumnIsReadWhereverItIs(): void
    {
        $path = $this->tempFile('txt', implode("\n", [
            ChargeFileReader::UNIQUE_ID_COLUMN . "\t" . self::TEXT_HEADER,
            "ID-1\t" . self::TEXT_ROW,
        ]));

        $rows = (new ChargeFileReader())->read($path);

        $this->assertSame('ID-1', $rows[0]->get(ChargeFileReader::UNIQUE_ID_COLUMN));
        $this->assertSame('71046', $rows[0]->get('chg_cpt'));
    }

    #[Test]
    public function giffordsNameForTheUniqueIdColumnIsRead(): void
    {
        // Named from the file after 2026-11-25 on: internal_oid, the header's last column.
        $path = $this->tempFile('txt', implode("\n", [
            self::TEXT_HEADER . "\tInternal_OID",
            self::TEXT_ROW . "\tGMC.RA1-B20261125123107001.1.00001@001",
        ]));

        $rows = (new ChargeFileReader())->read($path);

        $this->assertSame('GMC.RA1-B20261125123107001.1.00001@001', $rows[0]->get(ChargeFileReader::UNIQUE_ID_COLUMN));
        $this->assertSame('', $rows[0]->get('internal_oid'), 'it is known by our name only');
        $this->assertSame('GMC.XRAY', $rows[0]->get('chg_location'));
    }

    /**
     * @param list<string> $lines the lines after the header
     */
    #[Test]
    #[DataProvider('filesWithNoUniqueId')]
    public function anExtraFieldThatIsNotOnEveryRowNamesNothing(array $lines): void
    {
        $path = $this->tempFile('txt', implode("\n", [self::TEXT_HEADER, ...$lines]));

        $rows = (new ChargeFileReader())->read($path);

        $this->assertNotSame([], $rows);
        foreach ($rows as $row) {
            $this->assertFalse($row->has(ChargeFileReader::UNIQUE_ID_COLUMN));
            $this->assertSame('GMC.XRAY', $row->get('chg_location'));
        }
    }

    /**
     * @return array<string, array{list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function filesWithNoUniqueId(): array
    {
        return [
            'no row has one' => [[self::TEXT_ROW, self::TEXT_ROW]],
            'one row has a stray field' => [[self::TEXT_ROW, self::TEXT_ROW . "\tstray"]],
            'two fields too many' => [[self::TEXT_ROW . "\ta\tb"]],
            'the extra field is empty on every row' => [[self::TEXT_ROW . "\t", self::TEXT_ROW . "\t "]],
        ];
    }

    #[Test]
    public function aHeaderlessFileNotInTheSampleLayoutIsRejected(): void
    {
        $row = $this->sampleRow([]);
        array_pop($row);
        $path = $this->tempFile('txt', implode("\t", $this->sampleRow([])) . "\n" . implode("\t", $row) . "\n");

        $this->expectException(ChargeFileException::class);
        $this->expectExceptionMessage('line 2 has 112 fields, not the sample layout\'s 113 or 116 with the report columns');
        (new ChargeFileReader())->read($path);
    }

    #[Test]
    public function theHeaderlessBillingFeedIsReadWithItsReportColumns(): void
    {
        $report = 'EXAM: Chest, 2 views\\n\\nFINDINGS:\\tClear. \\"No change\\"';
        $first = [...$this->sampleRow(['pat_mrn' => 'MR0000000007', 'chg_cpt' => '71046']), '10/14/2026 09:31', 'Signed', $report];
        $second = [...$this->sampleRow(['pat_mrn' => 'MR0000000008', 'chg_cpt' => '73030']), '10/15/2026 16:02', 'Addendum', 'EXAM: Shoulder'];
        // As Gifford sends it: UTF-8 with a byte-order mark, under an .xlsx name.
        $path = $this->tempFile('xlsx', "\xEF\xBB\xBF" . implode("\t", $first) . "\r\n" . implode("\t", $second) . "\r\n");

        $rows = (new ChargeFileReader())->read($path);

        $this->assertCount(2, $rows);
        $this->assertSame('MR0000000007', $rows[0]->get('pat_mrn'));
        $this->assertSame('18', $rows[0]->get('ins3_relate'), 'the last sample column');
        $this->assertSame('10/14/2026 09:31', $rows[0]->get('report_signed'));
        $this->assertSame('Signed', $rows[0]->get('report_status'));
        $this->assertSame($report, $rows[0]->get('report_text'), 'the report is kept as sent, still escaped');
        $this->assertSame('Addendum', $rows[1]->get('report_status'));
    }

    #[Test]
    public function theBillingFeedsHeaderNameForTheSignedDateIsReadAsReportSigned(): void
    {
        // The 2026-11-18 file: a header line, the signed date/time named report_signed_on.
        $header = [...ChargeFileReader::SAMPLE_LAYOUT, 'report_signed_on', 'report_status', 'report_text'];
        $row = [...$this->sampleRow(['chg_cpt' => '71046']), '11/14/2026 10:05', 'Signed', 'EXAM: Chest'];
        $path = $this->tempFile('txt', implode("\t", $header) . "\r\n" . implode("\t", $row) . "\r\n");

        $rows = (new ChargeFileReader())->read($path);

        $this->assertCount(1, $rows);
        $this->assertSame(2, $rows[0]->line);
        $this->assertSame('11/14/2026 10:05', $rows[0]->get('report_signed'));
        $this->assertSame('Signed', $rows[0]->get('report_status'));
        $this->assertSame('EXAM: Chest', $rows[0]->get('report_text'));
    }

    #[Test]
    public function aHeaderlessFileMixingTheTwoLayoutsIsRejected(): void
    {
        $withReport = [...$this->sampleRow([]), '10/14/2026 09:31', 'Signed', 'EXAM: Chest'];
        $path = $this->tempFile('txt', implode("\t", $withReport) . "\n" . implode("\t", $this->sampleRow([])) . "\n");

        $this->expectException(ChargeFileException::class);
        $this->expectExceptionMessage('line 2 has 113 fields');
        (new ChargeFileReader())->read($path);
    }

    #[Test]
    public function aTextFileInAnotherEncodingIsRejected(): void
    {
        // Latin-1 "é" with no byte-order mark.
        $path = $this->tempFile('txt', "encounter_num\tpat_last\nGH1\tRen\xE9\n");

        $this->expectException(ChargeFileException::class);
        $this->expectExceptionMessage('not UTF-8, or UTF-16 with a byte-order mark');
        (new ChargeFileReader())->read($path);
    }

    /**
     * A row in the sample's column order, made-up values with $values over them.
     *
     * @param array<string, string> $values
     * @return list<string>
     */
    private function sampleRow(array $values): array
    {
        $defaults = [
            'encounter_num' => 'GH0000000004', 'pat_last' => 'Testpatient', 'pat_first' => 'Eve', 'pat_dob' => '03/25/1964',
            'pat_sex' => 'F', 'enc_dx_codes' => 'R05.9', 'prov_rend_npi' => '1234567893', 'chg_dos' => '08/25/2026',
            'chg_units' => '1', 'chg_pos' => '22', 'chg_accession' => 'A0000000004', 'chg_location' => 'GMC.XRAY',
            'ins3_relate' => '18',
        ];
        return array_map(
            static fn (string $column): string => $values[$column] ?? $defaults[$column] ?? '',
            ChargeFileReader::SAMPLE_LAYOUT
        );
    }

    /**
     * @param list<list<string|int|null>> $rows
     */
    private function xlsx(array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($rows as $r => $cells) {
            foreach ($cells as $c => $value) {
                if ($value === null) {
                    continue;
                }
                $coordinate = [$c + 1, $r + 1];
                if (is_int($value)) {
                    $sheet->setCellValue($coordinate, $value);
                } else {
                    $sheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_STRING);
                }
            }
        }
        $path = $this->tempFile('xlsx', '');
        (new Xlsx($spreadsheet))->save($path);
        return $path;
    }

    private function csv(string $content): string
    {
        return $this->tempFile('csv', $content);
    }

    private function tempFile(string $extension, string $content): string
    {
        $base = tempnam(sys_get_temp_dir(), 'gifford');
        if ($base === false) {
            throw new \RuntimeException('Could not create a temporary file');
        }
        unlink($base);
        $path = $base . '.' . $extension;
        file_put_contents($path, $content);
        $this->files[] = $path;
        return $path;
    }
}
