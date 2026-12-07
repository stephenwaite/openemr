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
            [
                'name' => '76881-76882',
                'cpts' => ['76881', '76882'],
                'codes' => ['M2551', 'C773', 'K4000'],
                'ranges' => [],
                'conditional' => ['C773', 'K4000'],
                'notes' => ['*C77.3 and K40.00 are only payable for CPT code 76882.'],
            ],
        ],
    ];

    /** The exams of FILE as the site keeps them: the asterisk turned into rules where it could be. */
    private const EXAMS = [
        [
            'name' => '93880-82',
            'cpts' => ['93880', '93882'],
            'codes' => ['I6521', 'R0989', 'G459'],
            'ranges' => [['E242', 'E244']],
            'only' => [],
            'requires' => [],
            'requires_one_of' => [],
            'once_per_lifetime' => false,
            'not_enforced' => false,
            'notes' => ['Use R09.89 for carotid bruit'],
        ],
        [
            'name' => 'Bone Density',
            'cpts' => ['77080'],
            'codes' => ['M810'],
            'ranges' => [],
            'only' => [],
            'requires' => [],
            'requires_one_of' => [],
            'once_per_lifetime' => false,
            'not_enforced' => false,
            'notes' => [],
        ],
        [
            'name' => '76881-76882',
            'cpts' => ['76881', '76882'],
            'codes' => ['M2551', 'C773', 'K4000'],
            'ranges' => [],
            'only' => ['C773' => ['76882'], 'K4000' => ['76882']],
            'requires' => [],
            'requires_one_of' => [],
            'once_per_lifetime' => false,
            'not_enforced' => false,
            'notes' => ['*C77.3 and K40.00 are only payable for CPT code 76882.'],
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
        if (!QueryUtils::existsTable('gifford_dx_list_part') || QueryUtils::fetchRecords("SHOW COLUMNS FROM `gifford_dx_exam` LIKE 'requires'") === []) {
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

        // The asterisk on 93880-82 says nothing a rule can be made of: counted, for a person.
        $this->assertSame(['exams' => 3, 'codes' => 8, 'notes' => 2, 'parts' => ['not_primary', 'unspecified', 'quick_pick'], 'kept' => false, 'unconverted' => 1], $loaded);
        $out = $this->lists->export(self::now());
        $this->assertIsArray($out);
        foreach (['not_primary', 'unspecified', 'quick_pick'] as $part) {
            $this->assertSame(self::FILE[$part], $out[$part], $part);
        }
        $this->assertSame(self::EXAMS, $out['exams']);
        $this->assertSame('2026-12-05', $out['made']);

        // The file written out loads back as it is, rules and all.
        $exam = $this->examId('76881-76882');
        $this->assertSame([], $this->lists->setRules($exam, 'M25.51', 'C77.3 K40.00', true, false, 7, self::now()));
        $before = $this->lists->export(self::now());
        $this->assertIsArray($before);
        $this->assertSame(0, $this->lists->import($before, true, 'out.json', 7, self::now())['unconverted']);
        $this->assertSame($before, $this->lists->export(self::now()));
    }

    public function testALaterLoadLeavesTheExamsUnlessToldToReplaceThem(): void
    {
        $this->lists->import(self::FILE, false, 'first.json', 7, self::now());
        $examId = $this->examId('Bone Density');
        $this->assertSame([1, 0, []], $this->lists->addCodes($examId, 'M81.8', '', 7, self::now()));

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
        $this->assertSame(self::EXAMS, $out['exams']);
    }

    public function testCodesAndRangesAreAddedAndRemoved(): void
    {
        [$examId, $errors] = $this->lists->addExam('Extremity US', '76881 76882', 7, self::now());
        $this->assertSame([], $errors);
        $this->assertIsInt($examId);

        $this->assertSame([4, 0, []], $this->lists->addCodes($examId, 'z87.891, F17210  f17.211; E24.2 - E24.4', '', 7, self::now()));
        // Entered again with CPT codes, those already on the list take them; all of the
        // exam's codes is no limit.
        $this->assertSame([1, 2, []], $this->lists->addCodes($examId, 'Z87.891 F17.213 E24.2-E24.4', '76882', 7, self::now()));
        $this->assertSame([0, 0, []], $this->lists->addCodes($examId, 'F17.210', '76881, 76882', 7, self::now()));

        $exam = $this->lists->exam($examId);
        $this->assertNotNull($exam);
        $this->assertSame(
            [['Z87.891', ['76882']], ['F17.210', []], ['F17.211', []], ['F17.213', ['76882']]],
            array_map(static fn (array $c): array => [$c['code'], $c['only']], $exam['codes'])
        );
        $this->assertSame([['E24.2', 'E24.4', ['76882']]], array_map(static fn (array $r): array => [$r['from'], $r['to'], $r['only']], $exam['ranges']));
        $this->assertSame([0, 1, []], $this->lists->addCodes($examId, 'Z87.891', '', 7, self::now()), 'entered with no CPT codes, the limit is cleared');

        // Nothing is added when any of it is wrong.
        $this->assertSame(
            [0, 0, ['12345 is not an ICD-10 code or a range of two', 'E24.4-E24.2: the range runs backwards']],
            $this->lists->addCodes($examId, 'F17.218 12345 E24.4 - E24.2', '', 7, self::now())
        );
        $this->assertSame(
            [0, 0, ['F17.21 is not a code valid for billing']],
            $this->lists->addCodes($examId, 'F17.21 F17.219', '', 7, self::now(), ['F17.21'])
        );
        $this->assertSame([0, 0, ['71271 is not a CPT code of this exam']], $this->lists->addCodes($examId, 'F17.219', '71271', 7, self::now()));
        $this->assertSame([0, 0, ['enter a diagnosis code']], $this->lists->addCodes($examId, '  ', '', 7, self::now()));
        $this->assertSame([0, 0, ['that exam is not on file']], $this->lists->addCodes($examId + 1000, 'F17.219', '', 7, self::now()));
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
        $this->assertSame([['id' => $examId, 'name' => 'Extremity US', 'cpts' => ['76881', '76882'], 'codes' => 3, 'ranges' => 0, 'notes' => 0, 'rules' => true, 'notEnforced' => false]], $this->lists->exams());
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
        $this->lists->addCodes($examId, 'Z87.891 F17.210 - F17.219', '', 7, self::now());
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
            [
                'name' => 'LD CT lung screen', 'cpts' => ['71271'], 'codes' => ['Z87891'], 'ranges' => [['F17210', 'F17219']], 'only' => [],
                'requires' => [], 'requires_one_of' => [], 'once_per_lifetime' => false, 'not_enforced' => false, 'notes' => ['Use Z87.891 or F17.21- for a low dose CT lung screen.'],
            ],
            self::exam($out, 'LD CT lung screen')
        );
        $this->assertSame([false, true], [$check->supportsExam(['76881'], ['C77.3']), $check->supportsExam(['76882'], ['C77.3'])]);
        $this->assertSame('no code on the Medicare list for 76881: C77.3 (76882 only)', $check->examProblem(['76881'], ['C77.3']));
        $this->assertNull($check->examProblem(['76881'], ['C77.3', 'M25.51']), 'another code supports 76881');
    }

    public function testAnExamCanRequireCodesAndBePaidOncePerPatient(): void
    {
        // The AAA screen: Z13.6, and either tobacco use or the family history.
        [$aaa] = $this->lists->addExam('AAA screen', '76706', 7, self::now());
        $this->assertIsInt($aaa);
        $this->lists->addCodes($aaa, 'Z13.6 Z84.89 Z87.891 F17.210', '', 7, self::now());
        $this->assertSame([], $this->lists->setRules($aaa, 'z13.6', 'Z87.891, F17.210 Z84.89', true, false, 7, self::now()));

        $exam = $this->lists->exam($aaa);
        $this->assertNotNull($exam);
        $this->assertSame([['Z13.6'], ['Z87.891', 'F17.210', 'Z84.89'], true], [$exam['requires'], $exam['requiresOneOf'], $exam['oncePerLifetime']]);
        $this->assertSame([['name' => 'AAA screen', 'cpts' => ['76706']]], $this->lists->oncePerLifetime());

        $this->lists->import(['not_primary' => [], 'unspecified' => [], 'quick_pick' => [], 'exams' => []], false, 'parts.json', 7, self::now());
        $out = $this->lists->export(self::now());
        $this->assertIsArray($out);
        $check = DxLists::fromArray($out);
        $this->assertNull($check->examProblem(['76706'], ['Z13.6', 'Z87.891']));
        $this->assertNull($check->examProblem(['76706'], ['Z84.89', 'Z13.6']));
        $this->assertSame('the Medicare list for 76706 requires Z13.6', $check->examProblem(['76706'], ['Z87.891']));
        $this->assertSame('the Medicare list for 76706 requires one of Z87.891, F17.210, Z84.89', $check->examProblem(['76706'], ['Z13.6']));
        $this->assertFalse($check->supportsExam(['76706'], ['Z13.6']));

        // What is wrong is not saved; empty lists clear the rules.
        $this->assertSame(
            ['a required code is a single code, not a range', 'Z13.60 is not a code valid for billing'],
            $this->lists->setRules($aaa, 'Z13.60', 'F17.210 - F17.219', false, false, 7, self::now(), ['Z13.60'])
        );
        $this->assertSame(['that exam is not on file'], $this->lists->setRules($aaa + 1000, '', '', false, false, 7, self::now()));
        $this->assertSame([], $this->lists->setRules($aaa, ' ', '', false, false, 7, self::now()));
        $this->assertSame([[], [], false], [$this->lists->exam($aaa)['requires'] ?? null, $this->lists->exam($aaa)['requiresOneOf'] ?? null, $this->lists->exam($aaa)['oncePerLifetime'] ?? null]);
        $this->assertSame([], $this->lists->oncePerLifetime());
    }

    public function testAnExamNotEnforcedKeepsItsListButHoldsNoCharge(): void
    {
        // 70471: no Vermont billing article, and Medicare paid R42 on it (remits, 2026-12-07).
        [$exam] = $this->lists->addExam('70471', '70471', 7, self::now());
        $this->assertIsInt($exam);
        $this->lists->addCodes($exam, 'I63.9 G45.9', '', 7, self::now());
        $this->lists->import(['not_primary' => [], 'unspecified' => [], 'quick_pick' => [], 'exams' => []], false, 'parts.json', 7, self::now());

        $out = $this->lists->export(self::now());
        $this->assertIsArray($out);
        $this->assertSame('no code on the Medicare list for the exam', DxLists::fromArray($out)->examProblem(['70471'], ['R42']), 'enforced until marked');

        $this->assertSame([], $this->lists->setRules($exam, '', '', false, true, 7, self::now()));
        $this->assertTrue($this->lists->exam($exam)['notEnforced'] ?? null);
        $summary = array_values(array_filter($this->lists->exams(), static fn (array $e): bool => $e['id'] === $exam));
        $this->assertTrue($summary[0]['notEnforced'] ?? null, 'the list of exams says so');

        $out = $this->lists->export(self::now());
        $this->assertIsArray($out);
        $this->assertIsArray($out['exams']);
        $written = array_values(array_filter($out['exams'], static fn (mixed $e): bool => is_array($e) && ($e['name'] ?? null) === '70471'));
        $this->assertIsArray($written[0] ?? null);
        $this->assertSame([true, ['I639', 'G459']], [$written[0]['not_enforced'] ?? null, $written[0]['codes'] ?? null], 'the list is still written out');
        $check = DxLists::fromArray($out);
        $this->assertNull($check->examProblem(['70471'], ['R42']));
        $this->assertNull($check->supportsExam(['70471'], ['R42']), 'checked as an exam with no list');

        // The flag goes through a load of the file it was written to.
        $this->lists->import($out, true, 'again.json', 7, self::now());
        $this->assertTrue($this->lists->exam($this->examId('70471'))['notEnforced'] ?? null);

        $this->assertSame([], $this->lists->setRules($this->examId('70471'), '', '', false, false, 7, self::now()));
        $out = $this->lists->export(self::now());
        $this->assertIsArray($out);
        $this->assertSame('no code on the Medicare list for the exam', DxLists::fromArray($out)->examProblem(['70471'], ['R42']), 'enforced again once cleared');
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
