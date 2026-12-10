<?php

/**
 * Isolated tests for the Gifford 837P rules: the service location, and the referring
 * and ordering provider of a charge from another visit than the encounter's.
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

use Cmsvt\OpenEMR\Modules\GiffordCharges\Billing\GiffordClaimRules;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Billing\LineReferrers;
use OpenEMR\Billing\Claim;
use OpenEMR\Billing\X12\Claim837PRules;
use OpenEMR\Billing\X12\LineProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class GiffordClaimRulesTest extends TestCase
{
    private const GIFFORD_FACILITY_ID = 7;

    private function claim(int $facilityId, string $claimType): Claim
    {
        $claim = $this->createStub(Claim::class);
        $claim->facility = ['id' => (string) $facilityId];
        $claim->method('claimType')->willReturn($claimType);
        return $claim;
    }

    private function inner(bool $sendsServiceFacility): Claim837PRules
    {
        $inner = $this->createStub(Claim837PRules::class);
        $inner->method('sendsServiceFacility')->willReturn($sendsServiceFacility);
        $inner->method('submitterIdentifier')->willReturn('INNER');
        $inner->method('warnings')->willReturn(['inner warning']);
        return $inner;
    }

    /**
     * @return array<string, array{int, string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function serviceFacilityProvider(): array
    {
        return [
            'Gifford, Medicare B: read location, no 2310C' => [self::GIFFORD_FACILITY_ID, 'MB', false],
            'Gifford, Medicare A: read location, no 2310C' => [self::GIFFORD_FACILITY_ID, 'MA', false],
            'Gifford, Medicaid: read location, no 2310C' => [self::GIFFORD_FACILITY_ID, 'MC', false],
            'Gifford, BCBS: Gifford in 2310C' => [self::GIFFORD_FACILITY_ID, 'BL', true],
            'Gifford, commercial (Medicare Advantage too): Gifford in 2310C' => [self::GIFFORD_FACILITY_ID, 'CI', true],
            'Gifford, other HCFA: Gifford in 2310C' => [self::GIFFORD_FACILITY_ID, '16', true],
            'another facility, Medicare: the site rules decide' => [3, 'MB', true],
        ];
    }

    #[Test]
    #[DataProvider('serviceFacilityProvider')]
    public function serviceFacilityByPayer(int $facilityId, string $claimType, bool $expected): void
    {
        $rules = new GiffordClaimRules($this->inner(true), self::GIFFORD_FACILITY_ID, $this->referrers([]));
        $this->assertSame($expected, $rules->sendsServiceFacility($this->claim($facilityId, $claimType), true));
    }

    #[Test]
    public function commercialKeepsTheSiteRulesAnswer(): void
    {
        // When the site's rules leave 2310C out (e.g. same NPI as the billing provider), so does this.
        $rules = new GiffordClaimRules($this->inner(false), self::GIFFORD_FACILITY_ID, $this->referrers([]));
        $this->assertFalse($rules->sendsServiceFacility($this->claim(self::GIFFORD_FACILITY_ID, 'BL'), true));
    }

    #[Test]
    public function otherDecisionsAreTheWrappedRules(): void
    {
        $rules = new GiffordClaimRules($this->inner(true), self::GIFFORD_FACILITY_ID, $this->referrers([]));
        $claim = $this->claim(self::GIFFORD_FACILITY_ID, 'MB');
        $this->assertSame('INNER', $rules->submitterIdentifier($claim));
        $this->assertSame(['inner warning'], $rules->warnings($claim));
    }

    #[Test]
    public function anOtherPayerWithNoAddressIsLeftOffAGiffordClaim(): void
    {
        $inner = $this->createStub(Claim837PRules::class);
        $inner->method('sendsOtherPayer')->willReturn(true);
        $rules = new GiffordClaimRules($inner, self::GIFFORD_FACILITY_ID, $this->referrers([]));
        $claim = $this->createStub(Claim::class);
        $claim->facility = ['id' => (string) self::GIFFORD_FACILITY_ID];
        $claim->method('payerStreet')->willReturnMap([[1, ''], [2, 'PO BOX 1']]);
        $this->assertFalse($rules->sendsOtherPayer($claim, 1), 'the catch-all commercial plan');
        $this->assertTrue($rules->sendsOtherPayer($claim, 2), 'a payer with an address');

        $claim->facility = ['id' => '3'];
        $this->assertTrue($rules->sendsOtherPayer($claim, 1), 'another facility: the site rules decide');
    }

    /**
     * @param array<int, LineProvider> $byBillingId
     */
    private function referrers(array $byBillingId): LineReferrers
    {
        $referrers = $this->createStub(LineReferrers::class);
        $referrers->method('ofBillingLine')->willReturnCallback(static fn (int $billingId): ?LineProvider => $byBillingId[$billingId] ?? null);
        return $referrers;
    }

    /**
     * A claim of two charges, billing lines 11 and 12, whose encounter names the
     * referring provider with NPI 1111111111.
     *
     * @param ?string $ordererNpi the encounter's ordering provider; null for none
     */
    private function twoChargeClaim(int $facilityId, ?string $ordererNpi): Claim
    {
        $claim = $this->claim($facilityId, 'BL');
        $claim->procs = [['id' => '11'], ['id' => '12']];
        $claim->referrer = ['npi' => '1111111111', 'lname' => 'First'];
        $claim->orderer = $ordererNpi === null ? false : ['npi' => $ordererNpi];
        return $claim;
    }

    #[Test]
    public function aChargeReferredByAnotherProviderNamesItsOwnOnItsLine(): void
    {
        $second = new LineProvider('Second', 'Sue', '2222222222');
        $rules = new GiffordClaimRules($this->inner(true), self::GIFFORD_FACILITY_ID, $this->referrers([
            11 => new LineProvider('First', 'Fay', '1111111111'),
            12 => $second,
        ]));
        $claim = $this->twoChargeClaim(self::GIFFORD_FACILITY_ID, null);

        $this->assertNull($rules->lineReferringProvider($claim, 0), 'the claim already names this one');
        $this->assertSame($second, $rules->lineReferringProvider($claim, 1));
        // No ordering provider on the encounter: none on the line either.
        $this->assertNull($rules->lineOrderingProvider($claim, 1));
    }

    #[Test]
    public function aChargeNotFromAGiffordFileNamesNoProviderOfItsOwn(): void
    {
        $rules = new GiffordClaimRules($this->inner(true), self::GIFFORD_FACILITY_ID, $this->referrers([]));
        $claim = $this->twoChargeClaim(self::GIFFORD_FACILITY_ID, '1111111111');

        $this->assertNull($rules->lineReferringProvider($claim, 0));
        $this->assertNull($rules->lineOrderingProvider($claim, 0));
        // A line the claim does not have.
        $this->assertNull($rules->lineReferringProvider($claim, 5));
    }

    #[Test]
    public function theOrderingProviderFollowsTheChargesOwnReferrerWhenTheImportSetIt(): void
    {
        $second = new LineProvider('Second', 'Sue', '2222222222');
        $rules = new GiffordClaimRules($this->inner(true), self::GIFFORD_FACILITY_ID, $this->referrers([12 => $second]));

        // Act 111: the import made the encounter's referring provider its ordering provider.
        $claim = $this->twoChargeClaim(self::GIFFORD_FACILITY_ID, '1111111111');
        $this->assertNull($rules->lineOrderingProvider($claim, 0), 'the first visit\'s charge keeps the encounter\'s');
        $this->assertSame($second, $rules->lineOrderingProvider($claim, 1));

        // An ordering provider a person chose is left on every line.
        $claim = $this->twoChargeClaim(self::GIFFORD_FACILITY_ID, '3333333333');
        $this->assertNull($rules->lineOrderingProvider($claim, 1));
        $this->assertSame($second, $rules->lineReferringProvider($claim, 1));
    }

    #[Test]
    public function anotherFacilitysClaimIsLeftToTheSiteRules(): void
    {
        $rules = new GiffordClaimRules($this->inner(true), self::GIFFORD_FACILITY_ID, $this->referrers([12 => new LineProvider('Second', 'Sue', '2222222222')]));
        $claim = $this->twoChargeClaim(3, '1111111111');

        $this->assertNull($rules->lineReferringProvider($claim, 1));
        $this->assertNull($rules->lineOrderingProvider($claim, 1));
    }

    #[Test]
    public function isGiffordEncounter(): void
    {
        $this->assertTrue(GiffordClaimRules::isGiffordEncounter($this->claim(7, 'MB'), 7));
        $this->assertFalse(GiffordClaimRules::isGiffordEncounter($this->claim(3, 'MB'), 7));
        // Setting unset (0): never a Gifford encounter.
        $this->assertFalse(GiffordClaimRules::isGiffordEncounter($this->claim(0, 'MB'), 0));
    }
}
