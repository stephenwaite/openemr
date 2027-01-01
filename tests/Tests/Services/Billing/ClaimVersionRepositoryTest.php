<?php

/**
 * Database tests for reading an encounter's claim history
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026-2027 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use OpenEMR\Billing\ClaimFiles\ClaimId;
use OpenEMR\Billing\ClaimFiles\ClaimVersion;
use OpenEMR\Billing\ClaimFiles\ClaimVersionRepository;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class ClaimVersionRepositoryTest extends TestCase
{
    private const PID = 99990261;
    private const ENCOUNTER = 99990262;
    private const PAYER = 99990263;

    protected function setUp(): void
    {
        $this->cleanUp();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO form_encounter (pid, encounter, date) VALUES (?, ?, '2026-11-03')",
            [self::PID, self::ENCOUNTER]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO insurance_companies (id, name) VALUES (?, 'TEST CLAIM PAYER')",
            [self::PAYER]
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO claims (patient_id, encounter_id, version, payer_id, status, payer_type, bill_time, process_time, process_file, target) ' .
            "VALUES (?, ?, 2, 0, 1, 0, '2026-11-20 08:00:00', NULL, NULL, NULL), " .
            "(?, ?, 1, ?, 2, 1, '2026-11-03 12:00:00', '2026-11-03 12:00:01', 'batch.txt', 'X12')",
            [self::PID, self::ENCOUNTER, self::PID, self::ENCOUNTER, self::PAYER]
        );
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testVersionsComeOldestFirstWithTheirPayer(): void
    {
        $repository = new ClaimVersionRepository();
        $claimId = $repository->claimId(self::ENCOUNTER);

        self::assertNotNull($claimId);
        self::assertEquals(new ClaimId(self::PID, self::ENCOUNTER), $claimId);
        self::assertEquals([
            new ClaimVersion(1, 2, 1, 'TEST CLAIM PAYER', '2026-11-03 12:00:00', '2026-11-03 12:00:01', 'batch.txt', 'X12'),
            new ClaimVersion(2, 1, 0, '', '2026-11-20 08:00:00', '', '', ''),
        ], $repository->versions($claimId));
    }

    public function testUnknownEncounterHasNoClaimId(): void
    {
        self::assertNull((new ClaimVersionRepository())->claimId(self::ENCOUNTER + 1));
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM claims WHERE patient_id = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM insurance_companies WHERE id = ?', [self::PAYER]);
    }
}
