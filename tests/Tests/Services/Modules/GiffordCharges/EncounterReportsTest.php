<?php

/**
 * Database tests for the report of a posted Gifford encounter and the link to it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\GiffordCharges;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Parse\ChargeRowParser;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\ChargeLineRepository;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Reader\RawRow;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Review\EncounterReportLink;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Review\EncounterReports;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Stage\ChargeBatchRepository;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Stage\StagedLine;
use Composer\Autoload\ClassLoader;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Utils\SQLUpgradeService;
use PHPUnit\Framework\TestCase;

class EncounterReportsTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-gifford-charges';

    private string $token = '';

    /** @var list<int> */
    private array $batchIds = [];

    private int $pid = 0;

    private int $encounter = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
        }
        $loader->addPsr4('Cmsvt\\OpenEMR\\Modules\\GiffordCharges\\', dirname(__DIR__, 5) . self::MODULE_DIR . '/src/');
        if (
            !QueryUtils::existsTable('gifford_charge_line')
            || QueryUtils::fetchRecords("SHOW COLUMNS FROM `gifford_charge_line` LIKE 'unique_id'") === []
        ) {
            $install = new SQLUpgradeService();
            $install->setRenderOutputToScreen(false);
            $install->setThrowExceptionOnError(true);
            $install->upgradeFromSqlFile('table.sql', dirname(__DIR__, 5) . self::MODULE_DIR);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = strtoupper(bin2hex(random_bytes(4)));
        $this->pid = random_int(700_000_000, 799_999_999);
        $this->encounter = random_int(700_000_000, 799_999_999);
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `patient_data` (`pid`, `pubpid`, `fname`, `mname`, `lname`, `DOB`, `sex`, `date`) VALUES (?, ?, 'Ann', 'B', 'Testpatient', '1964-03-25', 'Female', NOW())",
            [$this->pid, 'MRR' . $this->token]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `form_encounter` (`pid`, `encounter`, `date`, `reason`) VALUES (?, ?, '2026-08-20 00:00:00', 'test')",
            [$this->pid, $this->encounter]
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->batchIds as $batchId) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `gifford_charge_line` WHERE `batch_id` = ?', [$batchId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `gifford_charge_batch` WHERE `id` = ?', [$batchId]);
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM `form_encounter` WHERE `pid` = ?', [$this->pid]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `patient_data` WHERE `pid` = ?', [$this->pid]);
        parent::tearDown();
    }

    public function testAPostedEncounterListsItsReportsAndALaterChangedOne(): void
    {
        $first = $this->stage('RAD_FIRST.csv', '2026-10-22 10:00:00', [
            $this->row('A1' . $this->token, '70450', 'EXAM: CT head\\n\\nIMPRESSION: Normal.'),
            $this->row('A2' . $this->token, '72125', 'EXAM: CT cervical spine'),
            $this->row('A3' . $this->token, '73030', 'EXAM: Shoulder'),
        ]);
        $lines = new ChargeLineRepository();
        $at = new \DateTimeImmutable('2026-10-22 11:00:00');
        $lines->markPosted($first[0], $this->pid, $this->encounter, 0, $at);
        $lines->markPosted($first[1], $this->pid, $this->encounter, 0, $at);
        $lines->markPosted($first[2], $this->pid, $this->encounter + 1, 0, $at);
        // Sent again in a later file with an addendum: not posted, same patient and accession.
        $this->stage('RAD_SECOND.csv', '2026-10-24 10:00:00', [
            $this->row('A1' . $this->token, '70450', 'EXAM: CT head\\n\\nADDENDUM: Compared with 2025.', 'Addendum', '10/23/2026 08:02'),
        ]);

        $reports = (new EncounterReports())->forEncounter($this->pid, $this->encounter);

        $this->assertSame(['A1' . $this->token, 'A2' . $this->token], array_column($reports, 'accession'));
        $this->assertSame(['2026-08-20', ['70450'], 'Reader, Rae', '1234567893', 'Sender, Sue', '1987654321'], [
            $reports[0]->dateOfService, $reports[0]->codes, $reports[0]->radiologist, $reports[0]->radiologistNpi,
            $reports[0]->referrer, $reports[0]->referrerNpi,
        ]);
        $this->assertSame(
            [['Signed', "EXAM: CT head\n\nIMPRESSION: Normal."], ['Addendum', "EXAM: CT head\n\nADDENDUM: Compared with 2025."]],
            array_map(static fn ($report): array => [$report->status, $report->text], $reports[0]->reports)
        );
        $this->assertCount(1, $reports[1]->reports);
        $this->assertSame([], (new EncounterReports())->forEncounter($this->pid, $this->encounter + 2), 'an encounter with no Gifford line');
    }

    public function testThePatientAndEncounterHeadThePrintedReport(): void
    {
        $reports = new EncounterReports();

        $this->assertSame(
            ['name' => 'Testpatient, Ann B', 'dob' => '1964-03-25', 'mrn' => 'MRR' . $this->token, 'encounterDate' => '2026-08-20'],
            $reports->patient($this->pid, $this->encounter)
        );
        $this->assertNull($reports->patient($this->pid, $this->encounter + 1));
    }

    public function testTheEncounterPageShowsTheReportOnlyWhenThereIsOne(): void
    {
        [$with, $without] = $this->stage('RAD_LINK.csv', '2026-10-22 10:00:00', [
            $this->row('A1' . $this->token, '70450', 'EXAM: CT head\\n\\nIMPRESSION: <Normal>'),
            $this->row('A2' . $this->token, '73030', ''),
        ]);
        $lines = new ChargeLineRepository();
        $at = new \DateTimeImmutable('2026-10-22 11:00:00');
        $lines->markPosted($with, $this->pid, $this->encounter, 0, $at);
        $lines->markPosted($without, $this->pid, $this->encounter + 1, 0, $at);
        $block = new EncounterReportLink(new EncounterReports(), new OEGlobalsBag(['webroot' => '/openemr']));

        $html = $block->html($this->pid, $this->encounter);

        $this->assertStringContainsString(
            '<summary>Radiology Report: Accession A1' . $this->token . ' (70450); Radiologist: Reader, Rae; Referring Provider: Sender, Sue</summary>',
            $html
        );
        $this->assertStringContainsString('<div class="small text-muted">Signed; Signed on 10/21/2026 09:31; Reader, Rae (NPI 1234567893)</div>', $html);
        $this->assertStringContainsString(">EXAM: CT head\n\nIMPRESSION: &lt;Normal&gt;</pre>", $html);
        $this->assertStringContainsString(
            'href="/openemr' . self::MODULE_DIR . '/public/report.php?pid=' . $this->pid . '&amp;encounter=' . $this->encounter . '"',
            $html
        );
        $this->assertStringContainsString('>Print Radiology Report</a>', $html);
        $this->assertSame('', $block->html($this->pid, $this->encounter + 1), 'charges sent without a report');
        $this->assertSame('', $block->html($this->pid, $this->encounter + 2), 'not a Gifford encounter');
    }

    /**
     * @param list<array<string, string>> $rows
     * @return list<int> the staged lines' ids, in row order
     */
    private function stage(string $fileName, string $receivedAt, array $rows): array
    {
        $parser = new ChargeRowParser();
        $lines = [];
        foreach ($rows as $i => $values) {
            $raw = new RawRow($i + 2, $values);
            $lines[] = StagedLine::fromRow($raw, $parser->parse($raw));
        }
        $batchId = (new ChargeBatchRepository())->saveStagedBatch($fileName, bin2hex(random_bytes(32)), new \DateTimeImmutable($receivedAt), $lines);
        $this->batchIds[] = $batchId;

        return array_map(
            static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0,
            QueryUtils::fetchTableColumn('SELECT `id` FROM `gifford_charge_line` WHERE `batch_id` = ? ORDER BY `line_number`', 'id', [$batchId])
        );
    }

    /**
     * @return array<string, string>
     */
    private function row(string $accession, string $code, string $report, string $status = 'Signed', string $signed = '10/21/2026 09:31'): array
    {
        return [
            'encounter_num' => 'GH-' . $this->token,
            'pat_mrn' => 'MRR' . $this->token,
            'pat_last' => 'Testpatient',
            'pat_first' => 'Ann',
            'pat_sex' => 'F',
            'pat_dob' => '03/25/1964',
            'enc_dx_codes' => 'R42',
            'prov_rend_name' => 'Reader, Rae',
            'prov_rend_npi' => '1234567893',
            'prov_ref_name' => 'Sender, Sue',
            'prov_ref_npi' => '1987654321',
            'chg_dos' => '08/20/2026',
            'chg_cpt' => $code,
            'chg_units' => '1',
            'chg_accession' => $accession,
            'chg_location' => 'GHC.TEST',
            'report_signed' => $signed,
            'report_status' => $status,
            'report_text' => $report,
        ];
    }
}
