<?php

/**
 * Isolated tests for the rule deciding whether a suggested diagnosis posts or waits for a coder.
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

use Cmsvt\OpenEMR\Modules\GiffordCharges\Dx\DxLists;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Dx\DxRule;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Dx\DxSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DxRuleTest extends TestCase
{
    private static function lists(): DxLists
    {
        return DxLists::fromArray([
            'not_primary' => ['Z9181'],
            'unspecified' => ['R079'],
            'exams' => [
                ['name' => 'Bone Density', 'cpts' => ['77080'], 'codes' => ['Z13820', 'M810'], 'ranges' => [['E242', 'E244']]],
            ],
        ]);
    }

    /**
     * @return array<string, array{list<array{string, string}>, list<string>, list<string>, list<string>, string, string, DxSource, list<string>, list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function decisionProvider(): array
    {
        $s = DxSource::Suggestion;
        $g = DxSource::Gifford;
        $e = DxSource::Exam;
        $c = DxSource::Coder;

        return [
            'screening mammogram: Z12.31, whatever the suggestion' => [[['N63.10', 'high']], [], [], ['77067', '77063'], 'medicare', 'GMC.MAMMO', $e, ['Z12.31'], []],
            'screening mammogram: Gifford\'s first other valid code comes second' => [[], ['Z99.9Z', 'Z12.31', 'Z80.3', 'Z78.0'], ['Z99.9Z'], ['77067'], 'other', 'GMC.MAMMO', $e, ['Z12.31', 'Z80.3'], []],
            'screening with another exam on the accession: the usual rule' => [[], ['Z12.31'], [], ['77067', '77065'], 'other', 'GMC.MAMMO', $g, ['Z12.31'], []],
            'screening mammogram, Z12.31 not in the site\'s code set: the usual rule' => [[], [], ['Z12.31'], ['77067'], 'other', 'GMC.MAMMO', $c, [], ['no suggestion', 'Gifford sent no diagnosis']],
            'high: the suggestion posts' => [[['R07.9', 'high'], ['I10', 'medium']], ['I10', 'R07.9'], [], ['71046'], 'other', 'GMC.XRAY', $s, ['R07.9', 'I10'], []],
            'high, not among Gifford\'s: still posts' => [[['J18.9', 'high']], ['R07.9'], [], ['71046'], 'other', 'GMC.ED', $s, ['J18.9'], []],
            'high, Gifford sent none: posts' => [[['R07.9', 'high']], [], [], ['71046'], 'other', 'GMC.ED', $s, ['R07.9'], []],
            'high, more than two codes: the first two' => [[['J18.9', 'high'], ['R05.9', 'high'], ['I10', 'high']], [], [], ['71046'], 'other', 'GMC.ED', $s, ['J18.9', 'R05.9'], []],
            'high, an invalid code' => [[['R07.9', 'high'], ['S52.574A', 'high']], ['R07.9'], ['S52.574A'], ['71046'], 'other', 'GMC.ED', $c, [], ['not valid for coding: S52.574A']],
            'high, cannot be primary, any payer' => [[['Z91.81', 'high']], ['Z91.81'], [], ['71046'], 'other', 'GMC.CT', $c, [], ['first code cannot be primary']],
            'high, unspecified, Medicaid primary' => [[['R07.9', 'high']], ['R07.9'], [], ['71046'], 'medicaid', 'GMC.CT', $c, [], ['first code is unspecified (Medicaid primary)']],
            'high, unspecified, Medicare primary: posts' => [[['R07.9', 'high']], ['R07.9'], [], ['71046'], 'medicare', 'GMC.CT', $s, ['R07.9'], []],
            'high, Medicare exam, no code on its list' => [[['M85.80', 'high']], ['M85.80'], [], ['77080'], 'medicare', 'GMC.BD', $c, [], ['no code on the Medicare list for the exam']],
            'high, VA CCN follows the Medicare list' => [[['M85.80', 'high']], ['M85.80'], [], ['77080'], 'va ccn', 'GMC.BD', $c, [], ['no code on the Medicare list for the exam']],
            'high, VA CCN, a code on the list' => [[['E24.3', 'high']], ['E24.3'], [], ['77080'], 'va ccn', 'GMC.BD', $s, ['E24.3'], []],
            'high, Medicare Advantage exam, a later code on its list' => [[['M85.80', 'high'], ['Z13.820', 'high']], ['M85.80'], [], ['77080'], 'medicare advantage', 'GMC.BD', $s, ['M85.80', 'Z13.820'], []],
            'high, Medicare exam, a code inside a range' => [[['E24.3', 'high']], ['E24.3'], [], ['77080'], 'medicare', 'GMC.BD', $s, ['E24.3'], []],
            'high, Medicare exam, a code under the end of a range' => [[['E24.41', 'high']], ['E24.41'], [], ['77080'], 'medicare', 'GMC.BD', $s, ['E24.41'], []],
            'high, the exam list is Medicare\'s: other payers post' => [[['M85.80', 'high']], ['M85.80'], [], ['77080'], 'other', 'GMC.BD', $s, ['M85.80'], []],
            'medium: Gifford\'s first two post' => [[['J18.9', 'medium']], ['R05.9', 'I10', 'E11.9'], [], ['71046'], 'other', 'GMC.XRAY', $g, ['R05.9', 'I10'], []],
            'low: Gifford\'s post' => [[['J18.9', 'low']], ['R05.9'], [], ['71046'], 'other', 'GMC.XRAY', $g, ['R05.9'], []],
            'medium, Gifford sent none' => [[['J18.9', 'medium']], [], [], ['71046'], 'other', 'GMC.ED', $c, [], ['first code is not high confidence', 'Gifford sent no diagnosis']],
            'medium, the suggestion\'s invalid code does not matter' => [[['S52.574A', 'medium']], ['R05.9'], ['S52.574A'], ['71046'], 'other', 'GMC.ED', $g, ['R05.9'], []],
            'medium, Gifford\'s code is not valid' => [[['J18.9', 'medium']], ['Q99.9Z'], ['Q99.9Z'], ['71046'], 'other', 'GMC.ED', $c, [], ['first code is not high confidence', "Gifford's: not valid for coding: Q99.9Z"]],
            'medium, Gifford\'s first cannot be primary' => [[['J18.9', 'medium']], ['Z91.81'], [], ['71046'], 'other', 'GMC.ED', $c, [], ['first code is not high confidence', "Gifford's: first code cannot be primary"]],
            'medium, Gifford\'s third code is not looked at' => [[['J18.9', 'medium']], ['R05.9', 'I10', 'Q99.9Z'], ['Q99.9Z'], ['71046'], 'other', 'GMC.ED', $g, ['R05.9', 'I10'], []],
            'no suggestion: Gifford\'s post' => [[], ['R07.9'], [], ['71046'], 'other', 'GMC.MRI', $g, ['R07.9'], []],
            'no suggestion, Gifford sent none' => [[], [], [], ['71046'], 'other', 'GMC.MRI', $c, [], ['no suggestion', 'Gifford sent no diagnosis']],
            'surgery film: Gifford\'s, whatever the suggestion' => [[['Z96.642', 'high']], ['M16.12'], [], ['73501'], 'other', 'GMC.OR', $g, ['M16.12'], []],
            'surgery film, Gifford sent none' => [[['Z96.642', 'high']], [], [], ['73501'], 'other', 'GMC.OR', $c, [], ['film taken during surgery', 'Gifford sent no diagnosis']],
            'Gifford\'s on a Medicare exam, none on its list' => [[['Z13.820', 'medium']], ['M85.80'], [], ['77080'], 'medicare', 'GMC.BD', $c, [], ['first code is not high confidence', "Gifford's: no code on the Medicare list for the exam"]],
        ];
    }

    /**
     * @param list<array{string, string}> $suggested [code, confidence]
     * @param list<string> $gifford
     * @param list<string> $invalid
     * @param list<string> $cpts
     * @param list<string> $codes
     * @param list<string> $reasons
     */
    #[DataProvider('decisionProvider')]
    public function testDecide(array $suggested, array $gifford, array $invalid, array $cpts, string $payerClass, string $location, DxSource $source, array $codes, array $reasons): void
    {
        $suggestion = array_map(static fn (array $s): array => ['code' => $s[0], 'confidence' => $s[1]], $suggested);

        $decision = DxRule::decide($suggestion, $gifford, $invalid, $cpts, $payerClass, $location, self::lists());

        $this->assertSame([$source, $codes, $reasons], [$decision->source, $decision->codes, $decision->reasons]);
        $this->assertSame($source !== DxSource::Coder, $decision->posts());
    }

    public function testOnlyAScreeningMammogramIsCodedByExam(): void
    {
        $this->assertNull(DxRule::byExam([], ['Z12.31'], []));
        $this->assertNull(DxRule::byExam(['77066'], ['Z12.31'], []));
        $this->assertSame(['Z12.31'], DxRule::byExam(['77063', '77067'], ['Z12.31'], [])?->codes);
        $this->assertSame(DxRule::EXAM_SOURCE, DxRule::byExam(['77067'], [], [])?->exam);
        // With or without a second code from Gifford, when no incomplete screening came before.
        $this->assertSame(['Z12.31', 'R92.8'], DxRule::byExam(['77067'], ['R92.8'], [])?->codes);
        // R92.8 is not in the site's code set: the screening code is all the exam can say.
        $this->assertSame(['Z12.31'], DxRule::byExam(['77067'], ['Z12.31'], ['R92.8'], true)?->codes);
    }

    /**
     * @return array<string, array{list<string>, list<string>, list<string>, bool, ?list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function callBackProvider(): array
    {
        return [
            'diagnostic mammogram after a BI-RADS 0 screening' => [['77065'], ['R92.1'], [], true, ['R92.8', 'R92.1']],
            'with tomosynthesis on the accession' => [['77066', 'G0279'], ['N63.10', 'Z80.3'], [], true, ['R92.8', 'N63.10']],
            'breast ultrasound' => [['76642'], [], [], true, ['R92.8']],
            'Gifford sent R92.8 itself' => [['76641'], ['R92.8'], [], true, ['R92.8']],
            'the screening code never follows' => [['77065'], ['Z12.31', 'N64.4'], [], true, ['R92.8', 'N64.4']],
            'only the screening code from Gifford' => [['77065'], ['Z12.31'], [], true, ['R92.8']],
            'an invalid code from Gifford is passed over' => [['77065'], ['Q99.9Z', 'N63.20'], ['Q99.9Z'], true, ['R92.8', 'N63.20']],
            'additional views under the screening code' => [['77067'], ['Z12.31'], [], true, ['R92.8']],
            'the screening code with its 3-D add-on' => [['77063', '77067'], ['Z12.31', 'N63.10'], [], true, ['R92.8', 'N63.10']],
            'the screening was not read as incomplete' => [['77065'], ['R92.1'], [], false, null],
            'another exam on the accession' => [['77065', '71046'], ['R92.1'], [], true, null],
            'the add-on alone' => [['G0279'], ['R92.1'], [], true, null],
            'another exam altogether' => [['71046'], ['R05.9'], [], true, null],
            'R92.8 not in the site\'s code set' => [['77065'], ['R92.1'], ['R92.8'], true, null],
        ];
    }

    /**
     * @param list<string> $cpts
     * @param list<string> $gifford
     * @param list<string> $invalid
     * @param ?list<string> $codes null when the exam does not say
     */
    #[DataProvider('callBackProvider')]
    public function testAScreeningCallBackIsCodedByExam(array $cpts, array $gifford, array $invalid, bool $followsIncompleteScreening, ?array $codes): void
    {
        $decision = DxRule::byExam($cpts, $gifford, $invalid, $followsIncompleteScreening);

        $this->assertSame($codes, $decision?->codes);
        $this->assertSame($codes === null ? null : DxRule::CALL_BACK_SOURCE, $decision?->exam);
        $this->assertSame($codes === null ? null : DxSource::Exam, $decision?->source);
    }

    public function testACallBackPostsByExamWhateverTheSuggestion(): void
    {
        $suggested = [['code' => 'R92.1', 'confidence' => 'high']];

        $callBack = DxRule::decide($suggested, ['N63.10'], [], ['77065'], DxRule::OTHER, 'GMC.MAMMO', self::lists(), true);
        $diagnostic = DxRule::decide($suggested, ['N63.10'], [], ['77065'], DxRule::OTHER, 'GMC.MAMMO', self::lists());

        $this->assertSame([DxSource::Exam, ['R92.8', 'N63.10']], [$callBack->source, $callBack->codes]);
        $this->assertSame([DxSource::Suggestion, ['R92.1'], ''], [$diagnostic->source, $diagnostic->codes, $diagnostic->exam]);
    }

    /**
     * @return array<string, array{string, list<string>, list<string>, list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function smokingStatusProvider(): array
    {
        return [
            'screening code alone takes Z87.891' => ['71271', ['Z12.2'], ['Z12.2'], ['Z12.2', 'Z87.891']],
            'a second code gives way to it' => ['71271', ['Z12.2', 'I25.10'], ['Z12.2', 'I25.10'], ['Z12.2', 'Z87.891']],
            'Gifford\'s current smoker code past the first two' => ['71271', ['Z12.2', 'I25.10'], ['Z12.2', 'I25.10', 'K76.0', 'F17.210'], ['Z12.2', 'F17.210']],
            'Gifford\'s Z87.891 past the first two' => ['71271', ['R91.1', 'Z12.2'], ['R91.1', 'Z12.2', 'Z87.891'], ['R91.1', 'Z87.891']],
            'already carries F17.211' => ['71271', ['F17.211', 'Z12.2'], ['F17.211', 'Z12.2'], ['F17.211', 'Z12.2']],
            'already carries Z87.891 second' => ['71271', ['Z12.2', 'Z87.891'], [], ['Z12.2', 'Z87.891']],
            'F17.21 is not billable' => ['71271', ['Z12.2'], ['F17.21'], ['Z12.2']],
            'no codes at all' => ['71271', [], [], ['Z87.891']],
            'a current nicotine code that is not cigarettes stands' => ['71271', ['F17.200', 'Z12.2'], ['F17.200', 'Z12.2'], ['F17.200', 'Z12.2']],
            'Gifford sent F17.290 past the first two: no Z87.891' => ['71271', ['Z12.2', 'R91.1'], ['Z12.2', 'R91.1', 'F17.290'], ['Z12.2', 'R91.1']],
            'a cigarette code wins over another nicotine code' => ['71271', ['Z12.2'], ['F17.200', 'F17.210'], ['Z12.2', 'F17.210']],
            'another exam is left alone' => ['71250', ['R91.1'], ['R91.1'], ['R91.1']],
        ];
    }

    /**
     * @param list<string> $codes
     * @param list<string> $gifford
     * @param list<string> $expected
     */
    #[DataProvider('smokingStatusProvider')]
    public function testALungScreeningCarriesTheSmokingStatus(string $cpt, array $codes, array $gifford, array $expected): void
    {
        $this->assertSame($expected, DxRule::withSmokingStatus($cpt, $codes, $gifford));
    }

    public function testPayerClass(): void
    {
        $this->assertSame(
            ['medicaid', 'medicare', 'medicare advantage', 'medicare advantage', 'other', 'other'],
            array_map(DxRule::payerClass(...), ['MCD-VT', 'mcr-ab', 'BCBS-MCR', 'MCR-ADV', 'BCBS', ''])
        );
        // VA Community Care is told by the mapped company's payer ID, whatever the mnemonic.
        $this->assertSame(
            ['va ccn', 'va ccn', 'other', 'other'],
            [DxRule::payerClass('VACHOICE', 'VACCN'), DxRule::payerClass('ANYTHING', ' vaccn '), DxRule::payerClass('VACHOICE'), DxRule::payerClass('CHAMPVA', '84146')]
        );
    }

    public function testNormalize(): void
    {
        $this->assertSame(
            ['R07.9', 'I10', 'S52.571A', 'Z13.820', '', '', ''],
            array_map(DxRule::normalize(...), ['r079', 'I10', 's52.571a', ' Z13.820 ', '71046', 'R0', 'R07.912345'])
        );
    }

    public function testAnExamTheWorkbookDoesNotCoverHasNoList(): void
    {
        $lists = self::lists();

        $this->assertNull($lists->supportsExam(['71046'], ['R07.9']));
        $this->assertFalse($lists->supportsExam(['71046', '77080'], ['R07.9']));
        $this->assertTrue($lists->supportsExam(['77080'], ['R07.9', 'M81.0']));
    }

    public function testAFileThatIsNotAListsFileIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DxLists::fromFile(__FILE__);
    }

    /**
     * @param list<string> $codes
     * @param list<string> $gifford
     */
    #[DataProvider('unclearSmokingStatuses')]
    public function testUnclearSmokingStatus(string $cpt, array $codes, array $gifford, ?string $expected): void
    {
        $this->assertSame($expected, DxRule::unclearSmokingStatus($cpt, $codes, $gifford));
    }

    /**
     * @return array<string, array{string, list<string>, list<string>, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unclearSmokingStatuses(): array
    {
        return [
            'on the charge' => ['71271', ['F17.200', 'Z12.2'], [], 'F17.200'],
            'further down Gifford\'s list' => ['71271', ['Z12.2', 'R91.1'], ['Z12.2', 'R91.1', 'F17.290'], 'F17.290'],
            'has a status' => ['71271', ['Z12.2', 'F17.210'], ['F17.200', 'F17.210'], null],
            'former smoker' => ['71271', ['Z12.2', 'Z87.891'], [], null],
            'another exam' => ['71250', ['F17.200'], ['F17.200'], null],
        ];
    }
}
