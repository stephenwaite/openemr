<?php

/**
 * Isolated tests for the Secondary Medicare Type a Medicare policy behind another payer gets.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\GiffordCharges;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Model\EncounterRecord;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\AccidentOptions;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\SecondaryMedicareType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
class SecondaryMedicareTypeTest extends TestCase
{
    #[Test]
    #[DataProvider('primaries')]
    public function theTypeFollowsThePrimaryPayerAndTheAccident(string $primaryClaimType, bool $workersComp, ?string $accidentDate, string $expected): void
    {
        $visit = new EncounterRecord(
            'GH0000000001',
            new \DateTimeImmutable('2026-11-09'),
            null,
            $workersComp,
            $accidentDate === null ? null : new \DateTimeImmutable($accidentDate),
            '',
            ['S63.502A'],
            '1234567893',
            'Reader, Ray',
            '1234567893',
            'Sender, Sue',
            'GHC.TEST',
            '22',
        );

        $this->assertSame($expected, SecondaryMedicareType::behind($primaryClaimType, AccidentOptions::forVisit($visit, $primaryClaimType)));
    }

    /**
     * @return array<string, array{string, bool, ?string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function primaries(): array
    {
        return [
            'commercial: working aged' => ['CI', false, null, '12'],
            'a Blue plan' => ['BL', false, null, '12'],
            'no primary claim type' => ['', false, null, '12'],
            'Tricare: other federal agency' => ['CH', false, null, '16'],
            'another federal program' => ['of', false, null, '16'],
            'the VA' => ['VA', false, null, '42'],
            'a work comp payer' => ['WC', false, null, '15'],
            'an auto payer' => ['AM', false, '2026-11-02', '14'],
            'a liability payer' => ['LI', false, null, '47'],
            'a liability medical payer' => ['LM', false, null, '47'],
            'work comp said in the file, commercial primary' => ['CI', true, '2026-10-03', '15'],
            'an accident that is neither work nor auto' => ['CI', false, '2026-10-03', '12'],
        ];
    }

    #[Test]
    public function onlyMedicarePartBIsMedicare(): void
    {
        $this->assertTrue(SecondaryMedicareType::isMedicare('MB'));
        $this->assertTrue(SecondaryMedicareType::isMedicare(' mb '));
        foreach (['MC', 'MA', 'CH', 'CI', '16', ''] as $claimType) {
            $this->assertFalse(SecondaryMedicareType::isMedicare($claimType), $claimType);
        }
    }
}
