<?php

/**
 * A text statement batch made into a PDF, with and without a listener.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\Statement;

use OpenEMR\Billing\Statement\StatementFileOutput;
use OpenEMR\Events\Billing\TextStatementPdfEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

class StatementFileOutputPdfTest extends TestCase
{
    private const BATCH = "ANN CREDIT\nTOTAL DUE \$30.00\n\014BOB OWES\nTOTAL DUE \$50.00\n";

    public function testWithNoListenerTheBatchIsACourierPdf(): void
    {
        $pdf = $this->fileOutput(null)->textBatchPdf(self::BATCH);

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertStringContainsString('Courier', $pdf);
    }

    public function testAListenerThatGivesNoPdfLeavesTheCourierPdf(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(TextStatementPdfEvent::EVENT_NAME, static function (TextStatementPdfEvent $event): void {
        });

        $this->assertStringStartsWith('%PDF', $this->fileOutput($dispatcher)->textBatchPdf(self::BATCH));
    }

    public function testAListenerCanLayOutTheBatch(): void
    {
        $seen = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            TextStatementPdfEvent::EVENT_NAME,
            static function (TextStatementPdfEvent $event) use (&$seen): void {
                $seen[] = $event->batch;
                $event->setPdf('letterhead pdf');
            }
        );

        $this->assertSame('letterhead pdf', $this->fileOutput($dispatcher)->textBatchPdf(self::BATCH));
        $this->assertSame([self::BATCH], $seen);
    }

    private function fileOutput(?EventDispatcher $dispatcher): StatementFileOutput
    {
        return new StatementFileOutput('', '', false, false, '', new NullLogger(), $dispatcher);
    }
}
