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

use Cmsvt\OpenEMR\Modules\GiffordCharges\Measure\AddendumRequest;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Measure\Measure;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Measure\PendingMeasure;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Review\ReportView;
use PHPUnit\Framework\TestCase;

final class AddendumRequestTest extends TestCase
{
    private static function item(string $reader = 'Reader, Ray', ?ReportView $report = null): PendingMeasure
    {
        return new PendingMeasure(7, 70, 'RAD.txt', 2, 'Testpatient, Ann', 'M100', '2026-10-16', '74177', '26', 'ACC1', $reader,
            ['N28.1'], [Measure::M405], [], $report);
    }

    public function testTheTextNamesTheExamAndWhatIsMissingButNotThePatient(): void
    {
        $request = AddendumRequest::for(self::item(), 'ray@example.org', 'Cody Coder', new \DateTimeImmutable('2026-10-20 15:00'));

        $this->assertSame('ray@example.org', $request->to);
        $this->assertSame('Addendum request: accession ACC1, DOS 10/16/2026', $request->subject);
        $this->assertSame(implode("\n", [
            'Dr. Reader,',
            '',
            'Your read of 74177-26 on 10/16/2026, accession ACC1, has no statement we need for a quality measure:',
            '- ' . AddendumRequest::ask(Measure::M405),
            '',
            'If it applies, could you add an addendum to the report?',
            '',
            'Thank you,',
            'Cody Coder',
            'Care Management Solutions, billing for Rutland Radiologists PC',
        ]), $request->body);
        $this->assertStringNotContainsString('Testpatient', $request->body);
        $this->assertSame([4, false], [$request->daysSinceRead, $request->isLate()]);
    }

    public function testAReadMoreThanThirtyDaysOldIsLateCountedFromTheSignedDate(): void
    {
        $signed = new ReportView('Signed', '10/16/2026 09:15', 'text');
        $request = AddendumRequest::for(self::item('Ray Reader', $signed), '', 'Cody Coder', new \DateTimeImmutable('2026-12-22'));

        $this->assertSame([67, true], [$request->daysSinceRead, $request->isLate()]);
        $this->assertStringStartsWith('Dr. Reader,', $request->body);
        $this->assertSame('', $request->to);
        $this->assertFalse(AddendumRequest::for(self::item(), '', 'x', new \DateTimeImmutable('2026-11-15'))->isLate(), '30 days is still the normal course');
    }

    public function testEveryMeasureHasAnAsk(): void
    {
        foreach (Measure::cases() as $measure) {
            $this->assertNotSame('', AddendumRequest::ask($measure));
        }
    }
}
