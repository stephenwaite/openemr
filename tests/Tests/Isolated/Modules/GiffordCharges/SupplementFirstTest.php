<?php

/**
 * Isolated tests for the hold on a Medicare supplement sent as the primary payer.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\GiffordCharges;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Model\PolicyRecord;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\SupplementFirst;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
class SupplementFirstTest extends TestCase
{
    #[Test]
    public function aSupplementSentFirstIsHeldSayingWhereMedicareIs(): void
    {
        $this->assertSame(
            'supplement first: BCBSVT member ZIBV123 (BCBS VERMONT) is a Medicare supplement sent as the primary, with Medicare (MCR-AB) as payer 2; post it anyway to post it with Medicare first, or skip it',
            SupplementFirst::problem([self::policy(1, 'BCBSVT', 'ZIBV123'), self::policy(2, 'MCR-AB', '1AB2CD3EF45')], self::isMedicare(...))
        );
        $this->assertSame(
            "supplement first: BCBSVT member ZIBV123 (BCBS VERMONT) is a Medicare supplement sent as the primary, and the file has no Medicare; post it anyway, then add Medicare ahead of it on the patient's insurance, or skip it",
            SupplementFirst::problem([self::policy(1, 'BCBSVT', 'ZIBV123')], self::isMedicare(...))
        );
    }

    #[Test]
    public function otherPrimariesAndASupplementAfterMedicareAreNotHeld(): void
    {
        $this->assertNull(SupplementFirst::problem([self::policy(1, 'MCR-AB', '1AB2CD3EF45'), self::policy(2, 'BCBSVT', 'ZIBV123')], self::isMedicare(...)));
        $this->assertNull(SupplementFirst::problem([self::policy(1, 'BCBSVT', 'EVTV123'), self::policy(2, 'MCR-AB', '1AB2CD3EF45')], self::isMedicare(...)));
        $this->assertNull(SupplementFirst::problem([], self::isMedicare(...)));
    }

    #[Test]
    public function medicareFirstSwapsTheSupplementWithMedicareAndKeepsTheRest(): void
    {
        $policies = SupplementFirst::medicareFirst(
            [self::policy(1, 'BCBSVT', 'ZIBV123'), self::policy(2, 'AARP', 'A1'), self::policy(3, 'MCR-AB', '1AB2CD3EF45')],
            self::isMedicare(...)
        );

        $this->assertSame(
            [[1, 'MCR-AB', '1AB2CD3EF45'], [2, 'AARP', 'A1'], [3, 'BCBSVT', 'ZIBV123']],
            array_map(static fn (PolicyRecord $p): array => [$p->rank, $p->payerMnemonic, $p->memberId], $policies)
        );

        $alone = [self::policy(1, 'BCBSVT', 'ZIBV123')];
        $this->assertSame($alone, SupplementFirst::medicareFirst($alone, self::isMedicare(...)), 'no Medicare: as sent');
    }

    private static function isMedicare(PolicyRecord $policy): bool
    {
        return $policy->payerMnemonic === 'MCR-AB';
    }

    private static function policy(int $rank, string $mnemonic, string $memberId): PolicyRecord
    {
        return new PolicyRecord(
            $rank,
            $mnemonic,
            $mnemonic === 'BCBSVT' ? 'BCBS VERMONT' : $mnemonic,
            $memberId,
            '',
            '',
            'Testpatient',
            'Ann',
            null,
            'Female',
            'self',
        );
    }
}
