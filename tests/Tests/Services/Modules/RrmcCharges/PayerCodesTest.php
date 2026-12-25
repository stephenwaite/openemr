<?php

/**
 * Database tests for the RRMC payer code page's table work: a code mapped to
 * an insurance company of any id, the widened columns that hold such an id,
 * and step 3 finding the company through the mapping. Rows are invented and
 * removed afterwards.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\RrmcCharges;

use Cmsvt\OpenEMR\Modules\RrmcCharges\Account\AccountRecord;
use Cmsvt\OpenEMR\Modules\RrmcCharges\Lookup\DatabaseAccountFile;
use Cmsvt\OpenEMR\Modules\RrmcCharges\Lookup\HospFilePayerDirectory;
use Cmsvt\OpenEMR\Modules\RrmcCharges\Payer\PayerCode;
use Cmsvt\OpenEMR\Modules\RrmcCharges\Payer\PayerCodes;
use Composer\Autoload\ClassLoader;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\Utils\SQLUpgradeService;
use PHPUnit\Framework\TestCase;

class PayerCodesTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-rrmc-charges';

    /** Marks this run's insurance companies. */
    private string $token = '';

    /** @var list<int> insurance companies this test added */
    private array $companyIds = [];

    /** @var list<string> RRMC codes this test added */
    private array $codes = [];

    private string $actno = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
        }
        $loader->addPsr4('Cmsvt\\OpenEMR\\Modules\\RrmcCharges\\', dirname(__DIR__, 5) . self::MODULE_DIR . '/src/');

        // Run every time: the tables may be from before the payer columns were
        // widened, and table.sql's guards are what widens them on such a site.
        $install = new SQLUpgradeService();
        $install->setRenderOutputToScreen(false);
        $install->setThrowExceptionOnError(true);
        $install->upgradeFromSqlFile('table.sql', dirname(__DIR__, 5) . self::MODULE_DIR);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = 'T' . bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        foreach ($this->codes as $code) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `cmsvt_hospfile` WHERE `hospkey` = ?', [$code]);
        }
        foreach ($this->companyIds as $id) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `insurance_companies` WHERE `id` = ?', [$id]);
        }
        if ($this->actno !== '') {
            QueryUtils::sqlStatementThrowException('DELETE FROM `cmsvt_actfile` WHERE `actno` = ?', [$this->actno]);
        }
        parent::tearDown();
    }

    public function testThePayerColumnsHoldAnyCompanyId(): void
    {
        foreach ([['cmsvt_hospfile', 'insurancekey'], ['cmsvt_actfile', 'prins'], ['cmsvt_actfile', 'seins']] as [$table, $column]) {
            $row = QueryUtils::querySingleRow("SHOW COLUMNS FROM `{$table}` WHERE `Field` = ?", [$column], false);
            $this->assertIsArray($row);
            $this->assertSame('varchar(11)', strtolower(is_string($row['Type'] ?? null) ? $row['Type'] : ''), "{$table}.{$column}");
        }
    }

    public function testACodeIsMappedToACompanyOfAnyIdAndStepThreeFindsIt(): void
    {
        $payers = new PayerCodes();
        $big = $this->company(false);
        $small = $this->smallCompany();
        $code = $this->unusedCode();

        $payers->save($code, $big);
        $row = $this->row($payers, $code);
        $this->assertSame((string) $big, $row->companyKey);
        $this->assertSame($this->token . ' ' . $big, $row->companyName);
        $this->assertFalse($row->companyInactive);
        $this->assertSame(substr($this->token . ' ' . $big, 0, 18), $row->note);

        $found = (new HospFilePayerDirectory())->companyForRrmcCode($code);
        $this->assertNotNull($found, 'step 3 finds a company with an id over 999');
        $this->assertSame($big, $found->id);

        // The same code again changes its company; a small id is stored zero-filled, as the rules read it.
        $payers->save($code, $small);
        $row = $this->row($payers, $code);
        $this->assertSame(str_pad((string) $small, 3, '0', STR_PAD_LEFT), $row->companyKey);
        $this->assertSame($this->token . ' ' . $small, $row->companyName);
        $this->assertCount(1, QueryUtils::fetchRecords('SELECT `hospkey` FROM `cmsvt_hospfile` WHERE `hospkey` = ?', [$code]));

        $payers->remove($code);
        $this->assertNull($this->find($payers, $code));
        $this->assertNull((new HospFilePayerDirectory())->companyForRrmcCode($code));
    }

    public function testTheCompanyListLeavesOutInactiveOnesAndTheTableFlagsThem(): void
    {
        $payers = new PayerCodes();
        $active = $this->company(false);
        $inactive = $this->company(true);
        $ids = array_column($payers->companies(), 'id');
        $this->assertContains($active, $ids);
        $this->assertNotContains($inactive, $ids);
        $this->assertTrue($payers->companyExists($inactive));
        $this->assertFalse($payers->companyExists($this->unusedCompanyId()));

        $code = $this->unusedCode();
        $payers->save($code, $inactive);
        $this->assertTrue($this->row($payers, $code)->companyInactive);
    }

    public function testAnOldRowWhoseKeyIsNoCompanyIsShownAsSuch(): void
    {
        $payers = new PayerCodes();
        $code = $this->unusedCode();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `cmsvt_hospfile` (`hospkey`, `insurancekey`, `insurancename`) VALUES (?, ?, ?)',
            [$code, (string) $this->unusedCompanyId(), 'OLD NAME']
        );
        $row = $this->row($payers, $code);
        $this->assertNull($row->companyName);
        $this->assertSame('OLD NAME', $row->note);
    }

    public function testUnplacedCodesDropOutOnceTheyAreMapped(): void
    {
        $payers = new PayerCodes();
        $mapped = $this->unusedCode();
        $unmapped = $this->unusedCode();
        array_pop($this->codes); // never saved
        $payers->save($mapped, $this->company(false));
        $this->assertSame([$unmapped => 3], $payers->stillUnmapped([$mapped => 2, $unmapped => 3]));
    }

    public function testTheAccountFileKeepsACompanyIdOver999Whole(): void
    {
        $file = new DatabaseAccountFile();
        do {
            $this->actno = '9' . str_pad((string) random_int(0, 9_999_999), 7, '0', STR_PAD_LEFT);
        } while ($file->find($this->actno) !== null);
        $account = new AccountRecord();
        $account->actno = $this->actno;
        $account->garname = 'DOE;JANE';
        $account->prins = '10842';
        $account->seins = '1180';
        $file->save($account);
        $read = $file->find($this->actno);
        $this->assertNotNull($read);
        $this->assertSame('10842', $read->prins);
        $this->assertSame('1180', $read->seins);
    }

    private function find(PayerCodes $payers, string $code): ?PayerCode
    {
        foreach ($payers->all() as $row) {
            if ($row->rrmcCode === $code) {
                return $row;
            }
        }
        return null;
    }

    private function row(PayerCodes $payers, string $code): PayerCode
    {
        $row = $this->find($payers, $code);
        if ($row === null) {
            self::fail("no row for {$code}");
        }
        return $row;
    }

    /** A code no row has, removed with the test's rows. */
    private function unusedCode(): string
    {
        do {
            $code = 'Z' . strtoupper(bin2hex(random_bytes(2)));
        } while (QueryUtils::querySingleRow('SELECT 1 FROM `cmsvt_hospfile` WHERE `hospkey` = ?', [$code], false) !== false || in_array($code, $this->codes, true));
        $this->codes[] = $code;
        return $code;
    }

    private function unusedCompanyId(): int
    {
        do {
            $id = random_int(700_000, 899_999);
        } while (QueryUtils::querySingleRow('SELECT 1 FROM `insurance_companies` WHERE `id` = ?', [$id], false) !== false || in_array($id, $this->companyIds, true));
        return $id;
    }

    /** An invented insurance company with an id far over 999, named token + id. */
    private function company(bool $inactive): int
    {
        return $this->addCompany($this->unusedCompanyId(), $inactive);
    }

    /** An invented insurance company with a free id under 1000. */
    private function smallCompany(): int
    {
        for ($id = 999; $id > 900; $id--) {
            if (QueryUtils::querySingleRow('SELECT 1 FROM `insurance_companies` WHERE `id` = ?', [$id], false) === false) {
                return $this->addCompany($id, false);
            }
        }
        self::markTestSkipped('No free insurance company id between 901 and 999.');
    }

    private function addCompany(int $id, bool $inactive): int
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `insurance_companies` (`id`, `name`, `inactive`) VALUES (?, ?, ?)',
            [$id, $this->token . ' ' . $id, $inactive ? 1 : 0]
        );
        $this->companyIds[] = $id;
        return $id;
    }
}
