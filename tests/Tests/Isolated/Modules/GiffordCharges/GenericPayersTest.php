<?php

/**
 * Isolated tests for Gifford's generic payers, which always hold a visit.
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

use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\GenericPayers;
use PHPUnit\Framework\TestCase;

final class GenericPayersTest extends TestCase
{
    public function testTheFourCatchAllMnemonicsHoldInAnyCase(): void
    {
        foreach (['GENCOMM', 'GENWORKCOM', 'GENMCD', 'GENMCRADV', 'gencomm', ' GenMcd '] as $mnemonic) {
            $this->assertTrue(GenericPayers::holds($mnemonic), $mnemonic);
        }
    }

    public function testOtherPayersDoNotIncludingTheGenericBlueBilledToTheLocalPlan(): void
    {
        foreach (['GENBCBS', 'GEN', 'GENCOMM2', 'BCBSVT', 'MCDVT', ''] as $mnemonic) {
            $this->assertFalse(GenericPayers::holds($mnemonic), $mnemonic);
        }
    }

    public function testTheProblemNamesThePayerAndWhereToChooseTheInsurance(): void
    {
        $problem = GenericPayers::problem('gencomm', 'GENERIC COMMERCIAL');

        $this->assertSame(
            "generic payer: GENCOMM (GENERIC COMMERCIAL) does not say who the payer is; choose the patient's insurance company for it on Fees > Gifford Charges, or skip the line",
            $problem
        );
        $this->assertStringStartsWith(GenericPayers::PREFIX, $problem);
    }

    public function testOnlyTheCatchAllCommercialBehindAMedicarePrimaryCrossesOver(): void
    {
        $this->assertTrue(GenericPayers::crossesOver('GENCOMM', 2, true));
        $this->assertTrue(GenericPayers::crossesOver(' gencomm ', 3, true));
        $this->assertFalse(GenericPayers::crossesOver('GENCOMM', 1, true), 'the primary');
        $this->assertFalse(GenericPayers::crossesOver('GENCOMM', 2, false), 'behind a payer other than Medicare');
        $this->assertFalse(GenericPayers::crossesOver('GENWORKCOM', 2, true));
        $this->assertFalse(GenericPayers::crossesOver('GENMCD', 2, true));
    }
}
