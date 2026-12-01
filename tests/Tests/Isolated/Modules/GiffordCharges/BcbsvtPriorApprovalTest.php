<?php

/**
 * Isolated tests for the BCBSVT prior approval check of a Gifford charge.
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

use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\BcbsvtPriorApproval;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BcbsvtPriorApprovalTest extends TestCase
{
    #[DataProvider('chargeProvider')]
    public function testAChargeNeedsANumber(bool $expected, string $mnemonic, string $memberId, ?string $placeOfService, string $code): void
    {
        $this->assertSame($expected, BcbsvtPriorApproval::applies($mnemonic, $memberId, $placeOfService, $code));
    }

    /**
     * @return array<string, array{bool, string, string, ?string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function chargeProvider(): array
    {
        return [
            'a brain MRI for a BCBSVT outpatient' => [true, 'BCBSVT', 'ZIE123456789', '22', '70553'],
            'the federal plan' => [true, 'BCBSVTFED', 'R12345678', '22', '74177'],
            'the Medicare Advantage plan' => [true, 'BCBSVTADV', 'VBA123456789', '22', '72148'],
            'in any case, with spaces' => [true, ' bcbsvt ', ' zie123456789 ', '22', ' s8080 '],
            'the first code of the list' => [true, 'BCBSVT', 'ZIE123456789', '22', '74261'],
            'the last code of the list' => [true, 'BCBSVT', 'ZIE123456789', '22', '74185'],
            'the State of Vermont Total Choice Plan' => [false, 'BCBSVT', 'FVT123456789', '22', '70553'],
            'that plan in lower case' => [false, 'BCBSVT', 'fvt123456789', '22', '70553'],
            'the emergency room' => [false, 'BCBSVT', 'ZIE123456789', '23', '70553'],
            'an inpatient' => [false, 'BCBSVT', 'ZIE123456789', '21', '70553'],
            'no place of service' => [false, 'BCBSVT', 'ZIE123456789', null, '70553'],
            'a chest x-ray' => [false, 'BCBSVT', 'ZIE123456789', '22', '71046'],
            'a screening mammogram' => [false, 'BCBSVT', 'ZIE123456789', '22', '77067'],
            'the generic Blue payer' => [false, 'GENBCBS', 'ABC123456789', '22', '70553'],
            'another state\'s Blue plan' => [false, 'BCBSANTNH', 'ABC123456789', '22', '70553'],
            'Medicare' => [false, 'MCR-AB', '1EG4TE5MK72', '22', '70553'],
            'no primary payer' => [false, '', '', '22', '70553'],
        ];
    }

    public function testTheListHasEveryCodeOnce(): void
    {
        $list = (new \ReflectionClassConstant(BcbsvtPriorApproval::class, 'CODES'))->getValue();

        $this->assertIsArray($list);
        $codes = array_values(array_filter($list, is_string(...)));
        $this->assertCount(154, $codes);
        $this->assertCount(154, array_unique($codes));
    }

    public function testTheProblemNamesTheCodeAndWhatToDo(): void
    {
        $problem = BcbsvtPriorApproval::problem('BCBSVTVHP', 'CPT4', '70553');

        $this->assertSame(
            'prior approval: BCBSVT asks for prior approval of CPT4 70553 for an outpatient and the visit has no authorization number;'
            . " when primary care ordered it Vermont's Act 111 asks for none: post it anyway and the claim names the ordering"
            . ' provider on the line. Otherwise ask Gifford for the number, post it anyway and put the number on the'
            . " encounter's Misc Billing Options, or skip it",
            $problem
        );
        $this->assertStringStartsWith(BcbsvtPriorApproval::PREFIX, $problem);
        // The Medicare Advantage plan's claim does not name the ordering provider.
        $this->assertSame(
            'prior approval: BCBSVT asks for prior approval of CPT4 70553 for an outpatient and the visit has no authorization number;'
            . " ask Gifford for it, then post it anyway and put the number on the encounter's Misc Billing Options, or skip it",
            BcbsvtPriorApproval::problem('BCBSVTADV', 'CPT4', '70553')
        );
    }

    #[DataProvider('orderingProviderProvider')]
    public function testAClaimWithoutANumberNamesTheOrderingProvider(bool $expected, string $mnemonic, string $code): void
    {
        $this->assertSame($expected, BcbsvtPriorApproval::namesOrderingProvider($mnemonic, $code));
    }

    /**
     * @return array<string, array{bool, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function orderingProviderProvider(): array
    {
        return [
            'BCBSVT, MRI' => [true, 'BCBSVT', '70553'],
            'a BCBSVT plan, lower case' => [true, ' bcbsvtvhp ', '70553'],
            'the federal plan' => [true, 'BCBSVTFED', 'S8080'],
            'Medicare Advantage is not sent it' => [false, 'BCBSVTADV', '70553'],
            'a code off the list' => [false, 'BCBSVT', '71046'],
            'another payer' => [false, 'MVP', '70553'],
            'another state\'s Blue plan' => [false, 'GENBCBS', '70553'],
            'no primary payer' => [false, '', '70553'],
        ];
    }
}
