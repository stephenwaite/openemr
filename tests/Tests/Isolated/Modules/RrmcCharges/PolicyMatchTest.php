<?php

/**
 * Isolated tests for step 3's "is this the policy on file" comparison.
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

use Cmsvt\OpenEMR\Modules\RrmcCharges\Patient\PolicyMatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PolicyMatchTest extends TestCase
{
    /**
     * @param array<string, mixed> $current
     */
    #[DataProvider('policies')]
    public function testSame(bool $expected, array $current, int $companyId, string $policy, string $group): void
    {
        $this->assertSame($expected, PolicyMatch::same($current, $companyId, $policy, $group));
    }

    /**
     * @return array<string, array{bool, array<string, mixed>, int, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function policies(): array
    {
        return [
            'the same text' => [true, ['provider' => '3', 'policy_number' => '1EG4TE5MK73', 'group_number' => 'G100'], 3, '1EG4TE5MK73', 'G100'],
            'the company as a number' => [true, ['provider' => 3, 'policy_number' => 'A1', 'group_number' => ''], 3, 'A1', ''],
            'a group number 7.0.2 saved padded' => [true, ['provider' => '268', 'policy_number' => 'XYZ123', 'group_number' => '0005199     '], 268, 'XYZ123', '0005199'],
            'a blank group number 7.0.2 saved as spaces' => [true, ['provider' => '62', 'policy_number' => 'M1', 'group_number' => '            '], 62, 'M1', ''],
            'no group number on file' => [true, ['provider' => '62', 'policy_number' => 'M1', 'group_number' => null], 62, 'M1', ''],
            'a policy number saved padded' => [true, ['provider' => '2', 'policy_number' => 'ABC123   ', 'group_number' => 'G1'], 2, ' ABC123', 'G1 '],
            'another company' => [false, ['provider' => '413', 'policy_number' => 'A1', 'group_number' => ''], 95, 'A1', ''],
            'another policy number' => [false, ['provider' => '3', 'policy_number' => 'A1', 'group_number' => ''], 3, 'A2', ''],
            'another group number' => [false, ['provider' => '3', 'policy_number' => 'A1', 'group_number' => 'G1'], 3, 'A1', 'G2'],
            'a group number added' => [false, ['provider' => '3', 'policy_number' => 'A1', 'group_number' => ''], 3, 'A1', 'G1'],
            'leading zeros are part of the number' => [false, ['provider' => '3', 'policy_number' => '00123', 'group_number' => ''], 3, '123', ''],
            'spaces inside are part of the number' => [false, ['provider' => '3', 'policy_number' => 'AB 123', 'group_number' => ''], 3, 'AB123', ''],
            'no policy on file at all' => [false, [], 3, 'A1', ''],
        ];
    }
}
