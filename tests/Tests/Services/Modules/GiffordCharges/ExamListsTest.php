<?php

/**
 * The coders' lists in the site's database: loaded from the lists file, edited on Fees >
 * Gifford Dx Lists, and written back out as the file the suggestion runs read.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\GiffordCharges;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Dx\DxLists;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Dx\ExamLists;
use Composer\Autoload\ClassLoader;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\Utils\SQLUpgradeService;
use PHPUnit\Framework\TestCase;

class ExamListsTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-gifford-charges';
    private const TABLES = ['gifford_dx_exam_note', 'gifford_dx_exam_code', 'gifford_dx_exam', 'gifford_dx_list_part'];
    private const NOW = '2026-12-05 10:00:00';

    /** A lists file as gifford-dx-lists.py writes it, cut down. */
    private const FILE = [
        'source' => 'RadiologyDiags.ods',
        'made' => '2026-11-16',
        'not_primary' => ['R4182', 'Z0000'],
        'unspecified' => ['M549', 'R109'],
        'quick_pick' => [['Z87.891', 'LD CT LUNG SCREEN'], ['M25.56-', 'KNEE PAIN']],
        'exams' => [
            [
                'name' => '93880-82',
                'cpts' => ['93880', '93882'],
                'codes' => ['I6521', 'R0989', 'G459'],
                'ranges' => [['E242', 'E244']],
                'conditional' => ['G459'],
                'notes' => ['Use R09.89 for carotid bruit'],
            ],
            [
                'name' => 'Bone Density',
                'cpts' => ['77080'],
                'codes' => ['M810'],
                'ranges' => [],
                'conditional' => [],
                'notes' => [],
            ],
        ],
    ];

    private ExamLists $lists;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
        }
        $loader->addPsr4('Cmsvt\\OpenEMR\\Modules\\GiffordCharges\\', dirname(__DIR__, 5) . self::MODULE_DIR . '/src/');
        if (!QueryUtils::existsTable('gifford_dx_list_part')) {
            $install = new SQLUpgradeService();
            $install->setRenderOutputToScreen(false);
            $install->setThrowExceptionOnError(true);
            $install->upgradeFromSqlFile('table.sql', dirname(__DIR__, 5) . self::MODULE_DIR);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->lists = new ExamLists();
        $this->clear();
    }

    protected function tearDown(): void
    {
        $this->clear();
        parent::tearDown();
    }

    public function testTheFileLoadedIsTheFileWrittenBackOut(): void
    {
        $this->assertNull($this->lists->export(self::now()), 'nothing to write before the lists are loaded');

        $loaded = $this->lists->import(self::FILE, false, 'gifford-dx-lists.json', 7, self::now());

        $this->assertSame(['exams' => 2, 'codes' => 5, 'notes' => 1, 'parts' => ['not_primary', 'unspecified', 'quick_pick'], 'kept' => false], $loaded);
        $out = $this->lists->export(self::now());
        $this->assertIsArray($out);
        foreach (['not_primary', 'unspecified', 'quick_pick', 'exams'] as $part) {
            $this->assertSame(self::FILE[$part], $out[$part], $part);
        }
        $this->assertSame('2026-12-05', $out['made']);
    }

    public function testALaterLoadLeavesTheExamsUnlessToldToReplaceThem(): void
    {
        $this->lists->import(self::FILE, false, 'first.json', 7, self::now());
        $examId = $this->examId('Bone Density');
        $this->assertSame([1, []], $this->lists->addCodes($examId, 'M81.8', false, 7, self::now()));

        // A new Medicaid list comes in: the exams, with the coder's edit, stay.
        $newer = ['not_primary' => ['Z0000'], 'exams' => []] + self::FILE;
        $loaded = $this->lists->import($newer, false, 'second.json', 7, self::now());

        $this->assertTrue($loaded['kept']);
        $out = $this->lists->export(self::now());
        $this->assertIsArray($out);
        $this->assertSame(['Z0000'], $out['not_primary']);
        $this->assertSame(['M810', 'M818'], self::exam($out, 'Bone Density')['codes']);

        $loaded = $this->lists->import(self::FILE, true, 'third.json', 7, self::now());

        $this->assertFalse($loaded['kept']);
        $out = $this->lists->export(self::now());
        $this->assertIsArray($out);
        $this->assertSame(self::FILE['exams'], $out['exams']);
    }

    public function testCodesAndRangesAreAddedAndRemoved(): void
    {
        [$examId, $errors] = $this->lists->addExam('LD CT lung screen', '71271', 7, self::now());
        $this->assertSame([], $errors);
        $this->assertIsInt($examId);

        $this->assertSame([4, []], $this->lists->addCodes($examId, 'z87.891, F17210  f17.211; E24.2 - E24.4', false, 7, self::now()));
        $this->assertSame([1, []], $this->lists->addCodes($examId, 'Z87.891 F17.213 E24.2-E24.4', true, 7, self::now()), 'those on the list already are not added twice');

        $exam = $this->lists->exam($examId);
        $this->assertNotNull($exam);
        $this->assertSame(
            [['Z87.891', false], ['F17.210', false], ['F17.211', false], ['F17.213', true]],
            array_map(static fn (array $c): array => [$c['code'], $c['conditional']], $exam['codes'])
        );
        $this->assertSame([['E24.2', 'E24.4']], array_map(static fn (array $r): array => [$r['from'], $r['to']], $exam['ranges']));

        // Nothing is added when any of it is wrong.
        $this->assertSame(
            [0, ['12345 is not an ICD-10 code or a range of two', 'E24.4-E24.2: the range runs backwards']],
            $this->lists->addCodes($examId, 'F17.218 12345 E24.4 - E24.2', false, 7, self::now())
        );
        $this->assertSame(
            [0, ['F17.21 is not a code valid for billing']],
            $this->lists->addCodes($examId, 'F17.21 F17.219', false, 7, self::now(), ['F17.21'])
        );
        $this->assertSame([0, ['enter a diagnosis code']], $this->lists->addCodes($examId, '  ', false, 7, self::now()));
        $this->assertSame([0, ['that exam is not on file']], $this->lists->addCodes($examId + 1000, 'F17.219', false, 7, self::now()));
        $this->assertSame(['F17.21', 'F17.219'], ExamLists::singleCodes('f1721 F17.219 E24.2 - E24.4'));
        $this->assertCount(4, $this->lists->exam($examId)['codes'] ?? []);

        $this->lists->removeCode($examId, $exam['codes'][1]['id']);
        $this->lists->removeCode($examId, $exam['ranges'][0]['id']);
        // Another exam's row is not this exam's to remove.
        $this->lists->removeCode($examId + 1000, $exam['codes'][0]['id']);

        $exam = $this->lists->exam($examId);
        $this->assertNotNull($exam);
        $this->assertSame(['Z87.891', 'F17.211', 'F17.213'], array_column($exam['codes'], 'code'));
        $this->assertSame([], $exam['ranges']);
        $this->assertSame([['id' => $examId, 'name' => 'LD CT lung screen', 'cpts' => ['71271'], 'codes' => 3, 'ranges' => 0, 'notes' => 0]], $this->lists->exams());
    }

    public function testNotesAreAddedAndRemoved(): void
    {
        [$examId] = $this->lists->addExam('LD CT lung screen', '71271', 7, self::now());
        $this->assertIsInt($examId);

        $this->assertSame([], $this->lists->addNote($examId, "  Use Z87.891 or F17.21-\n for a low dose CT lung screen. ", 7, self::now()));
        $this->assertSame([], $this->lists->addNote($examId, 'Do not use Z12.2 alone.', 7, self::now()));
        $this->assertSame(['write a note of at most 500 characters'], $this->lists->addNote($examId, str_repeat('x', 501), 7, self::now()));
        $this->assertSame(['write a note of at most 500 characters'], $this->lists->addNote($examId, ' ', 7, self::now()));
        $this->assertSame(['that exam is not on file'], $this->lists->addNote($examId + 1000, 'Use it', 7, self::now()));

        $notes = $this->lists->exam($examId)['notes'] ?? [];
        $this->assertSame(['Use Z87.891 or F17.21- for a low dose CT lung screen.', 'Do not use Z12.2 alone.'], array_column($notes, 'note'));

        $this->lists->removeNote($examId, $notes[0]['id']);

        $this->assertSame(['Do not use Z12.2 alone.'], array_column($this->lists->exam($examId)['notes'] ?? [], 'note'));
    }

    public function testACptCodeBelongsToOneExam(): void
    {
        $this->lists->import(self::FILE, false, 'gifford-dx-lists.json', 7, self::now());

        $this->assertSame([null, ['93882 is on the exam 93880-82 already']], $this->lists->addExam('Carotids again', '93882 93883', 7, self::now()));
        $this->assertSame([null, ['there is an exam with that name already']], $this->lists->addExam('Bone Density', '77085', 7, self::now()));
        $this->assertSame([null, ['give at least one CPT code', 'give the exam a name of at most 64 characters']], $this->lists->addExam(' ', ' ', 7, self::now()));
        $this->assertSame([null, ['7708 is not a CPT or HCPCS code']], $this->lists->addExam('Short', '7708', 7, self::now()));

        $bone = $this->examId('Bone Density');
        $this->assertSame(['93880 is on the exam 93880-82 already'], $this->lists->setCpts($bone, '77080, 93880', 7, self::now()));
        $this->assertSame([], $this->lists->setCpts($bone, '77080, 77081 77080 g0130', 7, self::now()));

        $this->assertSame(['77080', '77081', 'G0130'], $this->lists->exam($bone)['cpts'] ?? []);
    }

    public function testTheFileWrittenOutIsWhatThePostingCheckReads(): void
    {
        $this->lists->import(self::FILE, false, 'gifford-dx-lists.json', 7, self::now());
        [$examId] = $this->lists->addExam('LD CT lung screen', '71271', 7, self::now());
        $this->assertIsInt($examId);
        $this->lists->addCodes($examId, 'Z87.891 F17.210 - F17.219', false, 7, self::now());
        $this->lists->addNote($examId, 'Use Z87.891 or F17.21- for a low dose CT lung screen.', 7, self::now());

        $out = $this->lists->export(self::now());
        $this->assertIsArray($out);
        $check = DxLists::fromArray($out);

        $this->assertFalse($check->supportsExam(['71271'], ['Z12.2']), 'Z12.2 alone does not support the lung screen');
        $this->assertTrue($check->supportsExam(['71271'], ['Z12.2', 'Z87.891']));
        $this->assertTrue($check->supportsExam(['71271'], ['F17.213']), 'a code inside the range');
        $this->assertTrue($check->supportsExam(['93882'], ['E24.3']), 'the lists loaded from the file still check');
        $this->assertNull($check->supportsExam(['70450'], ['R51.9']), 'an exam with no list is not checked');
        $this->assertSame(
            ['name' => 'LD CT lung screen', 'cpts' => ['71271'], 'codes' => ['Z87891'], 'ranges' => [['F17210', 'F17219']], 'conditional' => [], 'notes' => ['Use Z87.891 or F17.21- for a low dose CT lung screen.']],
            self::exam($out, 'LD CT lung screen')
        );
    }

    private function examId(string $name): int
    {
        foreach ($this->lists->exams() as $exam) {
            if ($exam['name'] === $name) {
                return $exam['id'];
            }
        }
        self::fail('no exam ' . $name);
    }

    /**
     * @param array<string, mixed> $file
     * @return array<array-key, mixed>
     */
    private static function exam(array $file, string $name): array
    {
        foreach (is_array($file['exams'] ?? null) ? $file['exams'] : [] as $exam) {
            if (is_array($exam) && ($exam['name'] ?? null) === $name) {
                return $exam;
            }
        }
        self::fail('no exam ' . $name . ' in the file');
    }

    private function clear(): void
    {
        foreach (self::TABLES as $table) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `' . $table . '`');
        }
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NOW);
    }
}
