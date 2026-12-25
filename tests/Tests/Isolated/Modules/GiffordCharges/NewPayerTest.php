<?php

/**
 * Isolated tests for a payer a person creates on the Gifford review page.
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

use Cmsvt\OpenEMR\Modules\GiffordCharges\Model\Address;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Payer\ElectronicPayer;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Payer\NewPayer;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Payer\PayerMapping;
use PHPUnit\Framework\TestCase;

final class NewPayerTest extends TestCase
{
    public function testAPaperPayerNeedsOnlyItsNameTypeAndAddress(): void
    {
        $payer = NewPayer::fromForm(' geha ', ' GEHA ', 17, ' PO BOX 21172 ', 'EAGAN', 'mn', '55121-1172', '', 0);

        $this->assertSame([], $payer->missing());
        $this->assertEquals(
            new PayerMapping('GEHA', 'GEHA', 17, new ElectronicPayer('', 0, new Address('PO BOX 21172', '', 'EAGAN', 'MN', '551211172'))),
            $payer->mapping()
        );
    }

    public function testAnElectronicPayerKeepsItsPayerIdAndPartner(): void
    {
        $mapping = NewPayer::fromForm('GEHA', 'GEHA', 17, 'PO BOX 21172', 'EAGAN', 'MN', '55121', 'wlpnt', 111462)->mapping();

        $this->assertSame(['WLPNT', 111462], [$mapping->electronic?->payerId, $mapping->electronic?->x12PartnerId]);
    }

    public function testEverythingMissingIsNamed(): void
    {
        $payer = NewPayer::fromForm('NEW', '', 0, '', 'EAGAN', 'Minn', '5512', 'x', 0);

        $this->assertSame(
            ['a name and an insurance type', 'a street and a city', 'a two-letter state', 'a zip of 5 or 9 digits', 'a payer ID of 2 to 15 letters and digits, or none'],
            $payer->missing()
        );
        $this->expectException(\LogicException::class);
        $payer->mapping();
    }

    public function testAnX12PartnerNeedsAPayerIdToSendTo(): void
    {
        $payer = NewPayer::fromForm('NEW', 'NEW PLAN', 17, 'PO BOX 1', 'EAGAN', 'MN', '55121', '', 111462);

        $this->assertSame(['a payer ID for the X12 partner to send to'], $payer->missing());
    }
}
