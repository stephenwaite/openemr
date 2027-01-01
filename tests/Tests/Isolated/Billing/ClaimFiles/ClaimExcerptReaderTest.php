<?php

/**
 * Isolated tests for picking one claim out of an X12 file
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026-2027 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\ClaimFiles;

use OpenEMR\Billing\ClaimFiles\ClaimExcerpt;
use OpenEMR\Billing\ClaimFiles\ClaimExcerptReader;
use OpenEMR\Billing\ClaimFiles\ClaimFileKind;
use OpenEMR\Billing\ClaimFiles\ClaimId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClaimExcerptReaderTest extends TestCase
{
    public function testClaimIsShownWithItsProviderAndPayerAndNothingAboutThePatient(): void
    {
        self::assertEquals([new ClaimExcerpt(ClaimFileKind::Claim, [
            'NM1*85*2*EXAMPLE CLINIC*****XX*1234567893',
            'N3*1 MAIN ST',
            'N4*RUTLAND*VT*05701',
            'REF*EI*123456789',
            'SBR*S*18*******CI',
            'NM1*PR*2*SECOND PAYER*****PI*TP002',
            'CLM*7-1234*98.50***11:B:7*Y*A*Y*Y',
            'REF*F8*ICN123',
            'NM1*82*1*DOCTOR*ANN****XX*1234567893',
            'SBR*P*18********MB',
            'CAS*CO*45*10.00',
            'NM1*PR*2*EXAMPLE PAYER*****PI*TP001',
            'LX*1',
            'SV1*HC:90656*98.50*UN*1***1',
            'DTP*472*D8*20261103',
            'LIN**N4*49281042550',
        ])], ClaimExcerptReader::read(X12Sample::claim(), new ClaimId(7, 1234)));
    }

    public function testClaimFollowedByAnotherStopsThere(): void
    {
        $excerpts = ClaimExcerptReader::read(X12Sample::claim(), new ClaimId(7, 12345));

        self::assertCount(1, $excerpts);
        self::assertSame(['SV1*HC:99212*50.00*UN*1***1'], array_slice($excerpts[0]->segments, -1));
        self::assertContains('NM1*PR*2*EXAMPLE PAYER*****PI*TP001', $excerpts[0]->segments);
    }

    public function testDependentsClaimKeepsTheSubscribersPayer(): void
    {
        $text = X12Sample::file('837', [
            'HL*1**20*1',
            'HL*2*1*22*1',
            'NM1*PR*2*EXAMPLE PAYER*****PI*TP001',
            'HL*3*2*23*0',
            'NM1*QC*1*SECRETLAST*KID',
            'CLM*7-1234*98.50',
        ]);

        self::assertEquals(
            [new ClaimExcerpt(ClaimFileKind::Claim, ['NM1*PR*2*EXAMPLE PAYER*****PI*TP001', 'CLM*7-1234*98.50'])],
            ClaimExcerptReader::read($text, new ClaimId(7, 1234))
        );
    }

    public function testRemittanceIsShownWithItsPayerAndCheck(): void
    {
        self::assertEquals([new ClaimExcerpt(ClaimFileKind::Remittance, [
            'TRN*1*CHECK77*1999999999',
            'N1*PR*EXAMPLE PAYER',
            'CLP*7-1234*1*98.50*88.50**MB*ICN123',
            'NM1*TT*2*SECOND PAYER*****PI*TP002',
            'SVC*HC:90656*98.50*88.50',
            'DTM*472*20261103',
            'CAS*CO*45*10.00',
        ])], ClaimExcerptReader::read(X12Sample::remittance(), new ClaimId(7, 1234)));
    }

    public function testStatusIsShownWithWhoReportedIt(): void
    {
        self::assertEquals([new ClaimExcerpt(ClaimFileKind::Status, [
            'NM1*PR*2*EXAMPLE PAYER*****PI*TP001',
            'TRN*2*7-1234',
            'STC*A2:20*20261105*WQ*98.50',
            'REF*1K*ICN123',
            'DTP*472*D8*20261103',
        ])], ClaimExcerptReader::read(X12Sample::status(), new ClaimId(7, 1234)));
    }

    public function testLastClaimOfAStatusOrRemittanceFileIsRead(): void
    {
        $status = ClaimExcerptReader::read(X12Sample::status(), new ClaimId(7, 12345));
        self::assertCount(1, $status);
        self::assertContains('STC*A3:21*20261105*U*50.00', $status[0]->segments);

        $remittance = X12Sample::file('835', ['TRN*1*CHECK77', 'CLP*7-1234*4*98.50*0']);
        self::assertEquals(
            [new ClaimExcerpt(ClaimFileKind::Remittance, ['TRN*1*CHECK77', 'CLP*7-1234*4*98.50*0'])],
            ClaimExcerptReader::read($remittance, new ClaimId(7, 1234))
        );
    }

    #[DataProvider('returnedNumberProvider')]
    public function testNumberIsMatchedAsPayersReturnIt(string $returned, int $expected): void
    {
        self::assertCount($expected, ClaimExcerptReader::read(X12Sample::remittance($returned), new ClaimId(7, 1234)));
    }

    /**
     * @return array<string, array{string, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function returnedNumberProvider(): array
    {
        return [
            'hyphen' => ['7-1234', 1],
            'space' => ['7 1234', 1],
            'nothing between' => ['71234', 1],
            'another patient' => ['8-1234', 0],
            'longer encounter' => ['7-12346', 0],
        ];
    }

    public function testOtherFilesHaveNoClaim(): void
    {
        $claimId = new ClaimId(7, 1234);

        self::assertSame([], ClaimExcerptReader::read('CLM*7-1234*98.50~', $claimId));
        self::assertSame([], ClaimExcerptReader::read(X12Sample::file('999', ['CLM*7-1234*98.50']), $claimId));
    }
}
