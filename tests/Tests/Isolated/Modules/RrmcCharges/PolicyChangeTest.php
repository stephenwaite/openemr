<?php

/**
 * Isolated tests for what step 3 does with a policy that is not the one on
 * file, and for telling whether RRMC sent the same policy in its last file.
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

use Cmsvt\OpenEMR\Modules\RrmcCharges\Account\AccountRecord;
use Cmsvt\OpenEMR\Modules\RrmcCharges\Account\PolicyNumber;
use Cmsvt\OpenEMR\Modules\RrmcCharges\Patient\PolicyAction;
use Cmsvt\OpenEMR\Modules\RrmcCharges\Patient\PolicyChange;
use Cmsvt\OpenEMR\Modules\RrmcCharges\Patient\SentBefore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PolicyChangeTest extends TestCase
{
    private const ON_FILE = ['provider' => '3', 'policy_number' => 'OLD111', 'group_number' => 'G1', 'date' => '2026-01-01'];

    private static function day(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date . ' 00:00:00');
    }

    #[Test]
    public function aFirstPolicyStartsJanuaryFirst(): void
    {
        $decision = PolicyChange::decide(null, 3, 'NEW222', 'G1', null, self::day('2026-11-12'), self::day('2026-11-24'));
        $this->assertSame(PolicyAction::Add, $decision->action);
        $this->assertSame('2026-01-01', $decision->start?->format('Y-m-d'));
        $this->assertNull($decision->priorEnd);
    }

    #[Test]
    public function theSamePolicyIsLeftWhateverTheAccountFileSays(): void
    {
        foreach ([null, true, false] as $sentBefore) {
            $decision = PolicyChange::decide(self::ON_FILE, 3, 'OLD111', 'G1   ', $sentBefore, self::day('2026-11-12'), self::day('2026-11-24'));
            $this->assertSame(PolicyAction::Leave, $decision->action);
        }
    }

    #[Test]
    public function aPolicyChangedInOpenEmrStaysWhenRrmcSendsWhatItSentBefore(): void
    {
        $decision = PolicyChange::decide(self::ON_FILE, 95, 'NEW222', '', true, self::day('2026-11-12'), self::day('2026-11-24'));
        $this->assertSame(PolicyAction::LeaveEdited, $decision->action);
        $this->assertNull($decision->start);
    }

    #[Test]
    public function aPolicyStaysAndIsReportedWhenTheAccountFileCannotTell(): void
    {
        $decision = PolicyChange::decide(self::ON_FILE, 3, 'NEW222', 'G1', null, self::day('2026-11-12'), self::day('2026-11-24'));
        $this->assertSame(PolicyAction::LeaveUnsure, $decision->action);
    }

    #[Test]
    public function aNewPolicyFromRrmcStartsOnTheDateOfServiceAndEndsTheOldOneTheDayBefore(): void
    {
        $decision = PolicyChange::decide(self::ON_FILE, 3, 'NEW222', 'G1', false, new \DateTimeImmutable('2026-11-12 14:30:00'), self::day('2026-11-24'));
        $this->assertSame(PolicyAction::Replace, $decision->action);
        $this->assertSame('2026-11-12 00:00', $decision->start?->format('Y-m-d H:i'));
        $this->assertSame('2026-11-11', $decision->priorEnd?->format('Y-m-d'));
    }

    #[Test]
    public function aNewPolicyOverAYearEndEndsTheOldOneInDecember(): void
    {
        $onFile = ['date' => '2026-01-01'] + self::ON_FILE;
        $decision = PolicyChange::decide($onFile, 62, 'NEW222', '', false, self::day('2027-01-01'), self::day('2027-01-05'));
        $this->assertSame(PolicyAction::Replace, $decision->action);
        $this->assertSame('2027-01-01', $decision->start?->format('Y-m-d'));
        $this->assertSame('2026-12-31', $decision->priorEnd?->format('Y-m-d'));
    }

    #[Test]
    public function aPolicyOnFileWithNoStartDateCanBeReplaced(): void
    {
        foreach ([null, '', '0000-00-00'] as $date) {
            $decision = PolicyChange::decide(['date' => $date] + self::ON_FILE, 3, 'NEW222', 'G1', false, self::day('2026-11-12'), self::day('2026-11-24'));
            $this->assertSame(PolicyAction::Replace, $decision->action);
        }
    }

    /**
     * @param ?string $firstService Y-m-d
     */
    #[Test]
    #[DataProvider('refusals')]
    public function aNewPolicyIsRefusedWhenTheDatesCannotWork(string $onFileStart, ?string $firstService, string $reason): void
    {
        $decision = PolicyChange::decide(
            ['date' => $onFileStart] + self::ON_FILE,
            3,
            'NEW222',
            'G1',
            false,
            $firstService === null ? null : self::day($firstService),
            self::day('2026-11-24')
        );
        $this->assertSame(PolicyAction::Refuse, $decision->action);
        $this->assertSame($reason, $decision->reason);
        $this->assertNull($decision->start);
    }

    /**
     * @return array<string, array{string, ?string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusals(): array
    {
        return [
            'the policy on file started on the date of service' => ['2026-11-12', '2026-11-12', PolicyChange::SAME_START],
            'the policy on file started after the date of service' => ['2026-11-20', '2026-11-12', PolicyChange::STARTS_LATER],
            'a late charge from last year' => ['2026-01-01', '2025-12-30', PolicyChange::STARTS_LATER],
            'no date of service in the file' => ['2026-01-01', null, PolicyChange::NO_SERVICE_DATE],
        ];
    }

    private static function account(string $prins, string $pripol, string $prgroup, string $seins = '', string $secpol = '', string $segroup = ''): AccountRecord
    {
        $account = new AccountRecord();
        $account->prins = $prins;
        $account->pripol = PolicyNumber::fromString($pripol);
        $account->prgroup = $prgroup;
        $account->seins = $seins;
        $account->secpol = PolicyNumber::fromString($secpol);
        $account->segroup = $segroup;
        return $account;
    }

    #[Test]
    public function aNewAccountCannotTell(): void
    {
        $this->assertNull(SentBefore::same(null, self::account('003', '1EG4TE5MK72', ''), true));
        $this->assertNull(SentBefore::same(null, self::account('003', '1EG4TE5MK72', '', '062', 'MG1', ''), false));
    }

    #[Test]
    public function thePrimaryIsComparedOnCompanyPolicyAndGroup(): void
    {
        $before = self::account('003', '1EG4TE5MK72', 'G100');
        $this->assertTrue(SentBefore::same($before, self::account('003', '1EG4TE5MK72', 'G100'), true));
        $this->assertTrue(SentBefore::same($before, self::account('3', '1EG4TE5MK72 ', 'G100  '), true), 'padding and leading zeros of the code');
        $this->assertFalse(SentBefore::same($before, self::account('002', '1EG4TE5MK72', 'G100'), true));
        $this->assertFalse(SentBefore::same($before, self::account('003', '1EG4TE5MK73', 'G100'), true));
        $this->assertFalse(SentBefore::same($before, self::account('003', '1EG4TE5MK72', 'G200'), true));
    }

    #[Test]
    public function valuesWiderThanTheAccountFilesColumnsAreComparedAsStored(): void
    {
        // The account file keeps ten characters of the group number, and used to keep "108" of company 10842.
        $before = self::account('108', 'ABC123', 'GROUP12345');
        $this->assertTrue(SentBefore::same($before, self::account('10842', 'ABC123', 'GROUP1234567'), true));
        $this->assertFalse(SentBefore::same($before, self::account('10842', 'ABC123', 'GROUP99999'), true));
        $this->assertFalse(SentBefore::same($before, self::account('10942', 'ABC123', 'GROUP12345'), true), 'not the start of the stored code');
        $now = self::account('10842', 'ABC123', 'GROUP12345');
        $this->assertTrue(SentBefore::same($now, self::account('10842', 'ABC123', 'GROUP12345'), true), 'an id kept whole');
        $this->assertFalse(SentBefore::same($now, self::account('1084', 'ABC123', 'GROUP12345'), true), 'an id kept whole is compared whole');
    }

    #[Test]
    public function aSecondaryWhosePolicyNumberWasSavedAsThePrimarysIsComparedAsThePrimaryIs(): void
    {
        // 7.0.2 saved the primary's policy number in the secondary's place:
        // RRMC's own number differs from it, which counts as a change.
        $before = self::account('003', '1EG4TE5MK72', '', '062', '1EG4TE5MK72', 'MG');
        $this->assertFalse(SentBefore::same($before, self::account('003', '1EG4TE5MK72', '', '062', 'MG555', 'MG'), false));
        $this->assertFalse(SentBefore::same($before, self::account('003', '1EG4TE5MK72', '', '095', 'MG555', 'MG'), false), 'another company is still a change');
        $this->assertFalse(SentBefore::same($before, self::account('003', '1EG4TE5MK72', '', '062', 'MG555', 'MG2'), false), 'another group number is still a change');
    }

    #[Test]
    public function aSecondarySavedByThePortIsComparedOnItsPolicyNumberToo(): void
    {
        $before = self::account('003', '1EG4TE5MK72', '', '062', 'MG555', 'MG');
        $this->assertTrue(SentBefore::same($before, self::account('003', '1EG4TE5MK72', '', '062', 'MG555', 'MG'), false));
        $this->assertFalse(SentBefore::same($before, self::account('003', '1EG4TE5MK72', '', '062', 'MG777', 'MG'), false));
        $this->assertTrue(SentBefore::same(self::account('003', 'A1', '', '', '', ''), self::account('003', 'A1', '', '', '', ''), false), 'no secondary before or now');
    }
}
