<?php

/**
 * Isolated tests for ranking the site's insurance companies against the name
 * and address RRMC sends with a miscellaneous payer. All data is invented.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\RrmcCharges;

require_once __DIR__ . '/autoload.php';

use Cmsvt\OpenEMR\Modules\RrmcCharges\Account\CompanyChoices;
use Cmsvt\OpenEMR\Modules\RrmcCharges\Lookup\PayerCompany;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CompanyChoicesTest extends TestCase
{
    #[Test]
    public function rrmcsNamesLoseTheWordsEveryPayerHas(): void
    {
        $this->assertSame(['USAA'], CompanyChoices::nameWords('USAA LIFE', true));
        $this->assertSame(['EZ'], CompanyChoices::nameWords('N HEALTH EZ', true), 'one letter is too short to search');
        $this->assertSame(['HEALTH'], CompanyChoices::nameWords('health', false), 'what the biller types is kept');
    }

    #[Test]
    public function streetNumbersAndZipsAreTheirDigits(): void
    {
        $this->assertSame(['211186'], CompanyChoices::streetNumbers('PO BOX 211186'));
        $this->assertSame([], CompanyChoices::streetNumbers('1 MAIN ST'), 'a house number under 100 says little');
        $this->assertSame('46082', CompanyChoices::zip('460822034'));
        $this->assertSame('', CompanyChoices::zip('0570'));
    }

    #[Test]
    public function theAddressOutranksTheName(): void
    {
        $sameBox = new PayerCompany(12, true, '', 'OTHER PLAN', 'PO BOX 211186', 'EAGAN', 'MN', '55121');
        $sameZip = new PayerCompany(13, true, '', 'ANOTHER', 'PO BOX 1', 'EAGAN', 'MN', '55121-0001');
        $sameName = new PayerCompany(11, true, '', 'EZ PLAN', 'PO BOX 9999', 'DALLAS', 'TX', '75201');
        $none = new PayerCompany(14, true, '', 'NOBODY', '', '', '', '');

        $ranked = CompanyChoices::rank([$none, $sameName, $sameZip, $sameBox], ['EZ'], ['211186'], '55121');

        $this->assertSame([[12, 6], [11, 3], [13, 2]], array_map(static fn(array $choice): array => [$choice[0]->id, $choice[1]], $ranked));
        $this->assertSame($sameBox, CompanyChoices::clearMatch($ranked));
    }

    #[Test]
    public function aNameOrATieIsNoClearMatch(): void
    {
        $first = new PayerCompany(1, true, '', 'USAA', '', '', '', '');
        $second = new PayerCompany(2, true, '', 'USAA LIFE', '', '', '', '');

        $this->assertNull(CompanyChoices::clearMatch(CompanyChoices::rank([$first], ['USAA'], [], '')), 'a name alone');
        $boxed = new PayerCompany(3, true, '', 'X', 'PO BOX 500', '', '', '78288');
        $alsoBoxed = new PayerCompany(4, true, '', 'Y', 'BOX 500', '', '', '78288');
        $this->assertNull(CompanyChoices::clearMatch(CompanyChoices::rank([$boxed, $alsoBoxed, $second], [], ['500'], '78288')), 'two with the same address');
        $this->assertSame([], CompanyChoices::rank([$first], [], [], ''), 'nothing to match on');
    }
}
