<?php

/**
 * Sunflower's letterhead layout for text statements.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace {
    $sunflowerModuleSrc = dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-sunflower/src/';
    if (!is_dir($sunflowerModuleSrc)) {
        throw new RuntimeException('oe-module-sunflower source not found at ' . $sunflowerModuleSrc);
    }
    spl_autoload_register(static function (string $class) use ($sunflowerModuleSrc): void {
        $prefix = 'Cmsvt\\OpenEMR\\Modules\\Sunflower\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $file = $sunflowerModuleSrc . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}

namespace OpenEMR\Tests\Isolated\Modules\Sunflower {

    use Cmsvt\OpenEMR\Modules\Sunflower\Globals\SunflowerGlobals;
    use Cmsvt\OpenEMR\Modules\Sunflower\Statements\StatementLetterhead;
    use OpenEMR\Core\OEGlobalsBag;
    use OpenEMR\Events\Billing\TextStatementPdfEvent;
    use PHPUnit\Framework\TestCase;

    class StatementLetterheadTest extends TestCase
    {
        public function testOffLeavesTheBatchToTheStockLayout(): void
        {
            $event = new TextStatementPdfEvent($this->statement('ANN', 3));

            (new StatementLetterhead(new OEGlobalsBag([])))->apply($event);

            $this->assertNull($event->getPdf());
        }

        public function testOnLaysOutOnePagePerShortStatement(): void
        {
            $event = new TextStatementPdfEvent($this->statement('ANN', 3) . "\014" . $this->statement('BOB', 3));

            (new StatementLetterhead(new OEGlobalsBag([SunflowerGlobals::STATEMENT_LETTERHEAD => '1'])))->apply($event);

            $pdf = $event->getPdf();
            $this->assertIsString($pdf);
            $this->assertStringStartsWith('%PDF', $pdf);
            $this->assertSame(2, preg_match_all('#/Type\s*/Page[^s]#', $pdf));
        }

        private function statement(string $name, int $detailLines): string
        {
            $lines = [$name, 'C/O GUARDIAN', '1 MAIN ST', 'TOPEKA KS 66604', ''];
            for ($i = 1; $i <= $detailLines; $i++) {
                $lines[] = "12/0{$i}/26 92004 EYE EXAM          100.00";
            }
            return implode("\n", [...$lines, '', '', 'CURRENT 100.00', 'TOTAL DUE $100.00']);
        }
    }
}
