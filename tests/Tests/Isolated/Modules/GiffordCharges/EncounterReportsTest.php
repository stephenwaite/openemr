<?php

/**
 * Isolated tests for the reports of a posted Gifford encounter.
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

use Cmsvt\OpenEMR\Modules\GiffordCharges\Review\EncounterReport;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Review\EncounterReports;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Review\ReportView;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EncounterReportsTest extends TestCase
{
    private const PID = 12;

    private const ENCOUNTER = 345;

    #[Test]
    public function anAccessionsChargesShareOneReport(): void
    {
        $reports = EncounterReports::build([
            self::line('A100', '71046', 'EXAM: Chest'),
            self::line('A100', '71046', 'EXAM: Chest'),
            self::line('A100', 'G9500', 'EXAM: Chest'),
        ], self::PID, self::ENCOUNTER);

        $this->assertEquals([
            new EncounterReport('A100', '2026-11-12', ['71046', 'G9500'], 'Reader, Rae', '1234567893', [
                new ReportView('Signed', '11/12/2026 09:31', 'EXAM: Chest'),
            ], 'Sender, Sue', '1987654321'),
        ], $reports);
    }

    #[Test]
    public function eachAccessionOfTheEncounterHasItsOwnReport(): void
    {
        $reports = EncounterReports::build([
            self::line('A100', '70450', 'EXAM: CT head'),
            self::line('A200', '72125', 'EXAM: CT cervical spine\n\nIMPRESSION: No fracture.'),
        ], self::PID, self::ENCOUNTER);

        $this->assertSame(['A100', 'A200'], array_column($reports, 'accession'));
        $this->assertSame("EXAM: CT cervical spine\n\nIMPRESSION: No fracture.", $reports[1]->reports[0]->text);
    }

    #[Test]
    public function aChangedReportSentLaterIsShownAfterTheFirst(): void
    {
        $resent = ['pid' => null, 'encounter' => null]
            + self::line('A100', '71046', 'EXAM: Chest\n\nADDENDUM: Compared with 2025.', 'Addendum', '11/14/2026 08:02');
        $reports = EncounterReports::build([self::line('A100', '71046', 'EXAM: Chest'), $resent], self::PID, self::ENCOUNTER);

        $this->assertCount(1, $reports);
        $this->assertSame(['71046'], $reports[0]->codes);
        $this->assertSame(['Signed', 'Addendum'], array_column($reports[0]->reports, 'status'));
        $this->assertSame('11/14/2026 08:02', $reports[0]->reports[1]->signed);
    }

    #[Test]
    public function onlyAccessionsPostedToTheEncounterWithAReportAreListed(): void
    {
        $elsewhere = ['encounter' => 346] + self::line('A300', '73030', 'EXAM: Shoulder');
        $reports = EncounterReports::build([
            self::line('A100', '71046', ''),
            $elsewhere,
            self::line('A200', '73630', 'EXAM: Foot'),
            ['raw_json' => 'not json'] + self::line('A400', '73110', 'EXAM: Wrist'),
        ], self::PID, self::ENCOUNTER);

        $this->assertSame(['A200'], array_column($reports, 'accession'));
        $this->assertSame([], EncounterReports::build([], self::PID, self::ENCOUNTER));
    }

    /**
     * A gifford_charge_line row posted to the encounter.
     *
     * @return array<string, int|string|null>
     */
    private static function line(string $accession, string $code, string $text, string $status = 'Signed', string $signed = '11/12/2026 09:31'): array
    {
        return [
            'mrn' => 'MR0001',
            'accession' => $accession,
            'date_of_service' => '2026-11-12',
            'code' => $code,
            'pid' => self::PID,
            'encounter' => self::ENCOUNTER,
            'raw_json' => json_encode([
                'prov_rend_name' => 'Reader, Rae',
                'prov_rend_npi' => '1234567893',
                'prov_ref_name' => 'Sender, Sue',
                'prov_ref_npi' => '1987654321',
                'report_status' => $status,
                'report_signed' => $signed,
                'report_text' => $text,
            ], JSON_THROW_ON_ERROR),
        ];
    }
}
