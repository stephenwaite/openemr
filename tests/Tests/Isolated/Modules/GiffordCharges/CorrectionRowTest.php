<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\GiffordCharges;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\CorrectionRow;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Reader\RawRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CorrectionRowTest extends TestCase
{
    /**
     * @return array<string, array{array<string, string>, ?CorrectionRow}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function rows(): array
    {
        return [
            'reversal' => [['action_type' => 'REVERSAL', 'chg_units' => '-1'], CorrectionRow::Reversal],
            'reversal, any case, positive units' => [['action_type' => ' Reversal ', 'chg_units' => '1'], CorrectionRow::Reversal],
            'addendum' => [['action_type' => 'ADDENDUM', 'chg_units' => '0', 'report_status' => 'Addendum'], CorrectionRow::Addendum],
            'addendum with no action_type' => [['chg_units' => '0', 'report_status' => 'Addendum'], CorrectionRow::Addendum],
            'charge' => [['action_type' => 'CHARGE', 'chg_units' => '1'], null],
            'a charge with negative units stays a charge' => [['action_type' => 'CHARGE', 'chg_units' => '-1'], null],
            'an addendum report sent as a charge' => [['action_type' => '', 'chg_units' => '1', 'report_status' => 'Addendum'], null],
            'units 0 on a signed report' => [['chg_units' => '0', 'report_status' => 'Signed'], null],
            'a file with no action_type column' => [['chg_units' => '1'], null],
        ];
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('rows')]
    public function testTheKindOfARow(array $values, ?CorrectionRow $expected): void
    {
        $this->assertSame($expected, CorrectionRow::of($values));
        $this->assertSame($expected, CorrectionRow::of(new RawRow(2, $values)));
    }

    public function testMedicareIsReopenedAndOtherPayersGetAReplacementClaim(): void
    {
        $this->assertStringContainsString('clerical reopening', CorrectionRow::claimRoute(true, 'ICN1'));
        $this->assertStringNotContainsString('ICN1', CorrectionRow::claimRoute(true, 'ICN1'));
        $this->assertStringContainsString('replacement claim', CorrectionRow::claimRoute(false, 'ICN1'));
        $this->assertStringContainsString('payer claim number ICN1', CorrectionRow::claimRoute(false, 'ICN1'));
        $this->assertStringContainsString('none on file yet', CorrectionRow::claimRoute(false, ''));
    }
}
