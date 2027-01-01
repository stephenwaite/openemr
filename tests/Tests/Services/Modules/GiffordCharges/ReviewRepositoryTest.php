<?php

/**
 * Database tests for the Gifford review page's lists and actions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\GiffordCharges;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Model\Address;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Parse\ChargeRowParser;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Payer\PayerMap;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\BcbsvtPriorApproval;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\ChargePoster;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\PriceBook;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Reader\RawRow;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Review\HeldLine;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Review\ReviewRepository;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Review\SkippedLine;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Review\UnmappedPayer;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Stage\ChargeBatchRepository;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Stage\StagedLine;
use Composer\Autoload\ClassLoader;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\Utils\SQLUpgradeService;
use PHPUnit\Framework\TestCase;
use Twig\Loader\FilesystemLoader;

class ReviewRepositoryTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-gifford-charges';

    private string $token = '';

    private int $batchId = 0;

    private int $companyId = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
        }
        $loader->addPsr4('Cmsvt\\OpenEMR\\Modules\\GiffordCharges\\', dirname(__DIR__, 5) . self::MODULE_DIR . '/src/');
        // Also when the tables are from before the newest column: table.sql adds what is missing.
        if (
            !QueryUtils::existsTable('gifford_payer_map')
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
        $this->companyId = QueryUtils::generateId();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `ins_type_code`) VALUES (?, ?, '', 17)",
            [$this->companyId, 'Mapped ' . $this->token]
        );
        (new PayerMap())->set('OLD' . $this->token, $this->companyId, new \DateTimeImmutable('2026-10-22 10:00:00'));
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `gifford_charge_line` WHERE `batch_id` = ?', [$this->batchId]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `gifford_charge_batch` WHERE `id` = ?', [$this->batchId]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `gifford_payer_map` WHERE `mnemonic` LIKE ?', ['%' . $this->token]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `insurance_companies` WHERE `id` = ?', [$this->companyId]);
        parent::tearDown();
    }

    public function testAHeldLineShowsWhatGiffordSentOnTheReviewPage(): void
    {
        [$lineId] = $this->stageHeld([
            [$this->row('NEW' . $this->token, 'A1' . $this->token), ['payer NEW' . $this->token . ' (NEW PLAN) is not mapped to an insurance company']],
        ]);
        $review = new ReviewRepository(new ChargeRowParser(), new PayerMap());
        $held = array_values(array_filter($review->heldLines(), static fn (HeldLine $l): bool => $l->id === $lineId));
        $this->assertCount(1, $held);
        $details = $held[0]->details;
        $this->assertNotNull($details);
        $this->assertSame('NEW PLAN (NEW' . $this->token . ')', $details->sections['Insurance 1']['Payer'] ?? null);

        // The panel as the pages include it, and the three pages compile with it.
        $twig = ServiceContainer::getTwig();
        $loader = $twig->getLoader();
        $this->assertInstanceOf(FilesystemLoader::class, $loader);
        $loader->addPath(__DIR__ . '/../../../../../interface/modules/custom_modules/oe-module-gifford-charges/templates', 'gifford');
        $html = $twig->render('@gifford/details.html.twig', ['details' => $details]);
        $this->assertStringContainsString('Details from Gifford', $html);
        $this->assertStringContainsString('NEW PLAN (NEW' . $this->token . ')', $html);
        $this->assertStringContainsString('03/25/1964', $html);
        $this->assertSame('', trim($twig->render('@gifford/details.html.twig', ['details' => null])));
        foreach (['review', 'measures', 'dx'] as $page) {
            $twig->load("@gifford/$page.html.twig");
        }
    }

    public function testListsUnmappedPayersAndHeldLinesAndActsOnThem(): void
    {
        [$unmapped, $correction] = $this->stageHeld([
            [$this->row('NEW' . $this->token, 'A1' . $this->token), ['payer NEW' . $this->token . ' (NEW PLAN) is not mapped to an insurance company']],
            [$this->row('OLD' . $this->token, 'A2' . $this->token), [ReviewRepository::CORRECTION_PREFIX . ' accession A2 was posted from an earlier file as 93005 x1; post this line too, or skip it']],
        ]);
        $review = new ReviewRepository(new ChargeRowParser(), new PayerMap());

        $payers = array_values(array_filter($review->unmappedPayers(), fn (UnmappedPayer $p): bool => str_ends_with($p->mnemonic, $this->token)));
        $this->assertEquals([new UnmappedPayer('NEW' . $this->token, 'NEW PLAN', 1, '2026-10-22 10:00:00')], $payers);

        $held = array_values(array_filter($review->heldLines(), fn (HeldLine $l): bool => in_array($l->id, [$unmapped, $correction], true)));
        $this->assertCount(2, $held);
        $this->assertSame(['Testpatient, Ann', 'GH-' . $this->token, false], [$held[0]->patientName, $held[0]->visitNumber, $held[0]->correction]);
        $this->assertTrue($held[1]->correction);
        $this->assertFalse($held[1]->repeat);
        $this->assertFalse($held[1]->expectedDenial);

        $now = new \DateTimeImmutable('2026-10-22 11:00:00');
        $this->assertTrue($review->release($correction, $now));
        $this->assertTrue($review->skip($unmapped, $now));
        $this->assertFalse($review->skip($unmapped, $now), 'a skipped line is no longer held');
        $this->assertSame(
            ['skipped:0', 'held:1'],
            QueryUtils::fetchTableColumn(
                "SELECT CONCAT(`status`, ':', `released`) AS s FROM `gifford_charge_line` WHERE `batch_id` = ? ORDER BY `line_number`",
                's',
                [$this->batchId]
            )
        );

        // The skip is listed, and can be undone: the line is held again, with its problems.
        $skipped = array_values(array_filter($review->skippedLines($now->modify('-60 days')), static fn (SkippedLine $l): bool => $l->id === $unmapped));
        $this->assertSame([['Testpatient, Ann', 'A1' . $this->token, '2026-10-22 11:00:00']], array_map(static fn (SkippedLine $l): array => [$l->patientName, $l->accession, $l->skippedAt], $skipped));
        $this->assertSame([], array_values(array_filter($review->skippedLines($now->modify('+1 day')), static fn (SkippedLine $l): bool => $l->id === $unmapped)), 'only skips since the time given');
        $later = new \DateTimeImmutable('2026-10-22 12:00:00');
        $this->assertFalse($review->unskip($correction, $later), 'a line that is not skipped is left alone');
        $this->assertTrue($review->unskip($unmapped, $later));
        $this->assertFalse($review->unskip($unmapped, $later), 'undone once');
        $back = array_values(array_filter($review->heldLines(), static fn (HeldLine $l): bool => $l->id === $unmapped));
        $this->assertCount(1, $back);
        $this->assertSame(['payer NEW' . $this->token . ' (NEW PLAN) is not mapped to an insurance company'], $back[0]->problems);
    }

    public function testAnUnmappedPayerCarriesTheAddressGiffordSends(): void
    {
        $this->stageHeld([
            // The first line has no address; a later one of the same payer does.
            [$this->row('ADR' . $this->token, 'A5' . $this->token), ['payer ADR is not mapped to an insurance company']],
            [
                $this->row('ADR' . $this->token, 'A6' . $this->token) + [
                    'ins1_payer_addr1' => 'PO BOX 21172',
                    'ins1_payer_city' => 'EAGAN',
                    'ins1_payer_state' => 'MN',
                    'ins1_payer_zip' => '55121',
                ],
                ['payer ADR is not mapped to an insurance company'],
            ],
        ]);
        $review = new ReviewRepository(new ChargeRowParser(), new PayerMap());

        $payers = array_values(array_filter($review->unmappedPayers(), fn (UnmappedPayer $p): bool => $p->mnemonic === 'ADR' . $this->token));

        $this->assertEquals(
            [new UnmappedPayer('ADR' . $this->token, 'NEW PLAN', 2, '2026-10-22 10:00:00', new Address('PO BOX 21172', '', 'EAGAN', 'MN', '55121'))],
            $payers
        );
    }

    public function testAHeldLineCarriesItsReport(): void
    {
        $report = ['report_signed' => '10/14/2026 09:31', 'report_status' => 'Addendum', 'report_text' => 'EXAM: Chest\\n\\nFINDINGS:\\tClear'];
        [$with, $without] = $this->stageHeld([
            [$this->row('NEW' . $this->token, 'A3' . $this->token) + $report, [PriceBook::EXPECTED_DENIAL_PREFIX . ' Gifford expects a denial']],
            [$this->row('NEW' . $this->token, 'A4' . $this->token), ['enc_dx_codes has no ICD-10 codes']],
        ]);
        $review = new ReviewRepository(new ChargeRowParser(), new PayerMap());

        $held = array_values(array_filter($review->heldLines(), static fn (HeldLine $l): bool => in_array($l->id, [$with, $without], true)));
        $this->assertCount(2, $held);
        $this->assertSame(
            ['Addendum', '10/14/2026 09:31', "EXAM: Chest\n\nFINDINGS:\tClear"],
            [$held[0]->report?->status, $held[0]->report?->signed, $held[0]->report?->text]
        );
        $this->assertNull($held[1]->report, 'a line from a file without report columns');
        $this->assertSame([true, false], [$held[0]->expectedDenial, $held[1]->expectedDenial], 'a GZ line can be released');
    }

    public function testALineHeldForItsSmokingStatusCanBePostedAnyway(): void
    {
        [$smoking, $other] = $this->stageHeld([
            [$this->row('NEW' . $this->token, 'S3' . $this->token), [ChargePoster::SMOKING_PREFIX . ' 71271 needs F17.21-']],
            [$this->row('NEW' . $this->token, 'S4' . $this->token), ['enc_dx_codes has no ICD-10 codes']],
        ]);
        $review = new ReviewRepository(new ChargeRowParser(), new PayerMap());

        $held = array_values(array_filter($review->heldLines(), static fn (HeldLine $l): bool => in_array($l->id, [$smoking, $other], true)));
        $this->assertSame([true, false], array_map(static fn (HeldLine $l): bool => $l->smokingStatus, $held));
    }

    public function testALineHeldForBcbsvtsPriorApprovalCanBePostedAnyway(): void
    {
        [$approval] = $this->stageHeld([
            [$this->row('OLD' . $this->token, 'A4' . $this->token), [BcbsvtPriorApproval::problem('BCBSVT', 'CPT4', '70553')]],
        ]);
        $review = new ReviewRepository(new ChargeRowParser(), new PayerMap());
        $held = array_values(array_filter($review->heldLines(), static fn (HeldLine $l): bool => $l->id === $approval));
        $this->assertCount(1, $held);
        $this->assertSame([true, false, false], [$held[0]->priorApproval, $held[0]->accident, $held[0]->onHold]);

        $this->assertTrue($review->release($approval, new \DateTimeImmutable('2026-10-22 11:00:00')));
        $this->assertSame(
            ['held:1'],
            QueryUtils::fetchTableColumn("SELECT CONCAT(`status`, ':', `released`) AS s FROM `gifford_charge_line` WHERE `id` = ?", 's', [$approval])
        );
    }

    public function testARepeatIsReleasedWithItsModifier(): void
    {
        [$repeat] = $this->stageHeld([
            [$this->row('OLD' . $this->token, 'A3' . $this->token), [ReviewRepository::REPEAT_PREFIX . ' CPT4 93005 is also on accession A2 for this patient on 2026-08-20; post it with modifier 76 (same physician) or 77 (another physician), or skip it if it is a duplicate']],
        ]);
        $review = new ReviewRepository(new ChargeRowParser(), new PayerMap());
        $held = array_values(array_filter($review->heldLines(), static fn (HeldLine $l): bool => $l->id === $repeat));
        $this->assertCount(1, $held);
        $this->assertSame([true, false], [$held[0]->repeat, $held[0]->correction]);

        $this->assertTrue($review->release($repeat, new \DateTimeImmutable('2026-10-22 11:00:00'), '77'));
        $this->assertSame(
            ['held:1:77'],
            QueryUtils::fetchTableColumn(
                "SELECT CONCAT(`status`, ':', `released`, ':', `added_modifier`) AS s FROM `gifford_charge_line` WHERE `id` = ?",
                's',
                [$repeat]
            )
        );

        $this->expectException(\InvalidArgumentException::class);
        $review->release($repeat, new \DateTimeImmutable('2026-10-22 11:00:00'), '59');
    }

    /**
     * @param list<array{array<string, string>, list<string>}> $rows row and the problems to hold it with
     * @return list<int>
     */
    private function stageHeld(array $rows): array
    {
        $parser = new ChargeRowParser();
        $lines = [];
        foreach ($rows as $i => [$values]) {
            $raw = new RawRow($i + 2, $values);
            $lines[] = StagedLine::fromRow($raw, $parser->parse($raw));
        }
        $this->batchId = (new ChargeBatchRepository())->saveStagedBatch('RAD_REVIEW.csv', bin2hex(random_bytes(32)), new \DateTimeImmutable('2026-10-22 10:00:00'), $lines);
        $ids = array_map(
            static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0,
            QueryUtils::fetchTableColumn('SELECT `id` FROM `gifford_charge_line` WHERE `batch_id` = ? ORDER BY `line_number`', 'id', [$this->batchId])
        );
        foreach ($rows as $i => [, $problems]) {
            QueryUtils::sqlStatementThrowException(
                "UPDATE `gifford_charge_line` SET `status` = 'held', `problems_json` = ? WHERE `id` = ?",
                [json_encode($problems, JSON_THROW_ON_ERROR), $ids[$i]]
            );
        }

        return $ids;
    }

    /**
     * @return array<string, string>
     */
    private function row(string $payer, string $accession): array
    {
        return [
            'encounter_num' => 'GH-' . $this->token,
            'pat_mrn' => 'MRR' . $this->token,
            'pat_last' => 'Testpatient',
            'pat_first' => 'Ann',
            'pat_sex' => 'F',
            'pat_dob' => '03/25/1964',
            'enc_dx_codes' => 'R42',
            'prov_rend_npi' => '1234567893',
            'chg_dos' => '08/20/2026',
            'chg_cpt' => '93005',
            'chg_units' => '1',
            'chg_accession' => $accession,
            'chg_location' => 'GHC.TEST',
            'ins1_rank' => '1',
            'ins1_mnemonic' => $payer,
            'ins1_payer_name' => 'NEW PLAN',
            'ins1_member_id' => '38097',
            'ins1_sub_name' => 'Testpatient, Ann',
            'ins1_sub_dob' => '03/25/1964',
            'ins1_sub_gender' => 'F',
            'ins1_relate' => '18',
        ];
    }
}
