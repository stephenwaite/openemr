<?php

/**
 * Isolated tests for the prior authorization number a Gifford visit posts with.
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

use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\PriorAuthorization;
use PHPUnit\Framework\TestCase;

final class PriorAuthorizationTest extends TestCase
{
    public function testTheNumberGoesOnTheFormAsSentWithoutTheSpacesAroundIt(): void
    {
        $this->assertSame('A123456789', PriorAuthorization::forForm(' A123456789 '));
        $this->assertSame('VA 0012345', PriorAuthorization::forForm('VA 0012345'));
        $this->assertSame('12345678901234567890', PriorAuthorization::forForm('12345678901234567890'), 'as long as the form holds');
    }

    public function testNoNumberOrOneTooLongForTheFormGivesNone(): void
    {
        $this->assertSame('', PriorAuthorization::forForm(''));
        $this->assertSame('', PriorAuthorization::forForm('   '));
        $this->assertSame('', PriorAuthorization::forForm('123456789012345678901'));
    }

    public function testAct111IsNotANumber(): void
    {
        foreach (['ACT111', ' act111 ', 'ACT 111', 'ACT-111', 'ACT111 PCP', 'ACT 111 ordered by primary care'] as $sent) {
            $this->assertTrue(PriorAuthorization::isAct111($sent), $sent);
            $this->assertSame('', PriorAuthorization::forForm($sent), $sent);
        }
        foreach (['', '123456789', 'ACT1112345', 'FACT111', 'VA0012345'] as $sent) {
            $this->assertFalse(PriorAuthorization::isAct111($sent), $sent);
        }
    }
}
