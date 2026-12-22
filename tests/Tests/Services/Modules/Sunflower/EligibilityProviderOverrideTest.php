<?php

/**
 * The Sunflower eligibility (270) provider override.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\Sunflower;

use Cmsvt\OpenEMR\Modules\Sunflower\Eligibility\EligibilityProviderOverride;
use Cmsvt\OpenEMR\Modules\Sunflower\Globals\SunflowerGlobals;
use Composer\Autoload\ClassLoader;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Billing\EligibilityRequestFilterEvent;
use PHPUnit\Framework\TestCase;

class EligibilityProviderOverrideTest extends TestCase
{
    private const USERNAME = 'sunflower-elig-test';

    private int $providerId = 0;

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
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
        $this->providerId = QueryUtils::sqlInsert(
            "INSERT INTO users (username, fname, lname, npi, active, authorized) VALUES (?, 'Test', 'Provider', ?, 1, 1)",
            [self::USERNAME, '1234567893']
        );
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    public function testTheConfiguredProviderAndReceiverNameReplaceTheRowsOwn(): void
    {
        $row = $this->apply([
            SunflowerGlobals::ELIG_PROVIDER_ID => $this->providerId,
            SunflowerGlobals::ELIG_RECEIVER_NAME => 'SUNFLOWER TEST EYECARE',
        ]);

        $this->assertSame($this->providerId, $row['providerID']);
        $this->assertSame('1234567893', $row['provider_npi']);
        $this->assertSame('SUNFLOWER TEST EYECARE', $row['facility_name']);
        $this->assertSame('kept', $row['other'], 'fields the override does not own pass through');
    }

    public function testABlankReceiverNameKeepsTheFacilityName(): void
    {
        $row = $this->apply([SunflowerGlobals::ELIG_PROVIDER_ID => $this->providerId, SunflowerGlobals::ELIG_RECEIVER_NAME => '']);

        $this->assertSame($this->providerId, $row['providerID']);
        $this->assertSame('Main Street Clinic', $row['facility_name']);
    }

    public function testNoProviderSetLeavesTheRowAlone(): void
    {
        $this->assertSame($this->originalRow(), $this->apply([SunflowerGlobals::ELIG_PROVIDER_ID => 0, SunflowerGlobals::ELIG_RECEIVER_NAME => 'IGNORED']));
    }

    public function testAProviderWithoutAnNpiLeavesTheRowForEdi270ToReport(): void
    {
        QueryUtils::sqlStatementThrowException("UPDATE users SET npi = '' WHERE id = ?", [$this->providerId]);

        $this->assertSame($this->originalRow(), $this->apply([SunflowerGlobals::ELIG_PROVIDER_ID => $this->providerId]));
    }

    /**
     * @param array<string, int|string> $settings
     * @return array<mixed>
     */
    private function apply(array $settings): array
    {
        $event = new EligibilityRequestFilterEvent($this->originalRow());
        (new EligibilityProviderOverride(new OEGlobalsBag($settings)))->apply($event);
        return $event->getRow();
    }

    /**
     * @return array<string, int|string>
     */
    private function originalRow(): array
    {
        return [
            'providerID' => 99,
            'provider_npi' => '1111111112',
            'facility_name' => 'Main Street Clinic',
            'other' => 'kept',
        ];
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE username = ?', [self::USERNAME]);
    }
}
