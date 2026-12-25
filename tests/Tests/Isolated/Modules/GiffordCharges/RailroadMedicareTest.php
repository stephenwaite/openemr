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

use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\RailroadMedicare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RailroadMedicareTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function cases(): array
    {
        return [
            'railroad on file, same MBI' => ['00882', '1EG4TE5MK73', '1EG4TE5MK73', true],
            'case and spaces do not matter' => [' 00882 ', '1eg4te5mk73', ' 1EG4TE5MK73 ', true],
            'a different member id' => ['00882', '1EG4TE5MK73', '2AB3CD4EF56', false],
            'no member id sent' => ['00882', '', '', false],
            'the policy on file is not railroad' => ['14512', '1EG4TE5MK73', '1EG4TE5MK73', false],
        ];
    }

    #[DataProvider('cases')]
    public function testKeeps(string $onFilePayerId, string $onFileMember, string $sentMember, bool $keeps): void
    {
        $this->assertSame($keeps, RailroadMedicare::keeps($onFilePayerId, $onFileMember, $sentMember));
    }
}
