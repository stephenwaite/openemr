<?php

/**
 * Sunflower's statement log (patient_statements).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\Sunflower;

use Cmsvt\OpenEMR\Modules\Sunflower\Statements\StatementLog;
use Composer\Autoload\ClassLoader;
use OpenEMR\Billing\Statement\StatementDelivery;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Events\Billing\PatientStatementSentEvent;
use PHPUnit\Framework\TestCase;

class StatementLogTest extends TestCase
{
    /** A made-up chart id no patient has; cleanup removes its rows. */
    private const PID = 990011;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
        }
        $loader->addPsr4(
            'Cmsvt\\OpenEMR\\Modules\\Sunflower\\',
            dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-sunflower/src/'
        );
        $tableSql = file_get_contents(dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-sunflower/table.sql');
        foreach (explode(';', is_string($tableSql) ? $tableSql : '') as $statement) {
            $start = strpos($statement, 'CREATE TABLE');
            if ($start !== false) {
                QueryUtils::sqlStatementThrowException(substr($statement, $start));
            }
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    public function testAMailedStatementLogsOneRowPerEncounterWithTheAmountOnTheFirst(): void
    {
        $this->send([501, 502], StatementDelivery::Pdf, 80.25, 77);

        $this->assertSame(
            [
                ['501', '2026-12-22', 'mail', '80.25', '77', '9'],
                ['502', '2026-12-22', 'mail', '0.00', '77', '9'],
            ],
            $this->rows()
        );
    }

    public function testEmailAndPortalKeepTheirMethod(): void
    {
        $this->send([501], StatementDelivery::Email, 10.0, 78);
        $this->send([502], StatementDelivery::Portal, 20.0, null);

        $this->assertSame(
            [
                ['501', '2026-12-22', 'email', '10.00', '78', '9'],
                ['502', '2026-12-22', 'portal', '20.00', null, '9'],
            ],
            $this->rows()
        );
    }

    /**
     * @param list<int> $encounters
     */
    private function send(array $encounters, StatementDelivery $delivery, float $amount, ?int $documentId): void
    {
        (new StatementLog())->record(
            new PatientStatementSentEvent(self::PID, $encounters, $delivery, '2026-12-22', $amount, $documentId, 9)
        );
    }

    /**
     * @return list<list<?string>>
     */
    private function rows(): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT encounter, statement_date, method, amount, document_id, created_by FROM patient_statements WHERE pid = ? ORDER BY id',
            [self::PID]
        );
        return array_map(
            static fn(array $row): array => array_map(
                static fn(mixed $v): ?string => is_scalar($v) ? (string) $v : null,
                array_values($row)
            ),
            $rows
        );
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_statements WHERE pid = ?', [self::PID]);
    }
}
