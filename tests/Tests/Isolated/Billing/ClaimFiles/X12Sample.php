<?php

/**
 * Made-up X12 files for the claim file tests: the claim wanted is 7-1234, and 7-12345 is beside it
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026-2027 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\ClaimFiles;

final class X12Sample
{
    private function __construct()
    {
    }

    public static function claim(): string
    {
        return self::file('837', [
            'HL*1**20*1',
            'NM1*85*2*EXAMPLE CLINIC*****XX*1234567893',
            'N3*1 MAIN ST',
            'N4*RUTLAND*VT*05701',
            'REF*EI*123456789',
            'HL*2*1*22*0',
            'SBR*P*18*GROUP9*GROUP NAME*****MB',
            'NM1*IL*1*SECRETLAST*JANE****MI*MEMBER99',
            'N3*9 PATIENT RD',
            'DMG*D8*19600229*F',
            'NM1*PR*2*EXAMPLE PAYER*****PI*TP001',
            'CLM*7-12345*50.00***11:B:1*Y*A*Y*Y',
            'SV1*HC:99212*50.00*UN*1***1',
            'HL*3*1*22*0',
            'SBR*S*18*GROUP9*GROUP NAME*****CI',
            'NM1*IL*1*SECRETLAST*JANE****MI*MEMBER99',
            'NM1*PR*2*SECOND PAYER*****PI*TP002',
            'CLM*7-1234*98.50***11:B:7*Y*A*Y*Y',
            'REF*F8*ICN123',
            'REF*EA*CHART5',
            'HI*ABK:E119',
            'NM1*82*1*DOCTOR*ANN****XX*1234567893',
            'SBR*P*18*GROUP1*******MB',
            'CAS*CO*45*10.00',
            'NM1*IL*1*SECRETLAST*JANE****MI*MEMBER99',
            'N3*9 PATIENT RD',
            'NM1*PR*2*EXAMPLE PAYER*****PI*TP001',
            'LX*1',
            'SV1*HC:90656*98.50*UN*1***1',
            'DTP*472*D8*20261103',
            'LIN**N4*49281042550',
        ]);
    }

    public static function remittance(string $claimId = '7-1234'): string
    {
        return self::file('835', [
            'BPR*I*88.50*C*ACH*CTX*01*BANKROUTING*DA*BANKACCOUNT',
            'TRN*1*CHECK77*1999999999',
            'N1*PR*EXAMPLE PAYER',
            'N1*PE*EXAMPLE CLINIC*XX*1234567893',
            'LX*1',
            'CLP*7-12345*1*50.00*50.00**MB*OTHERICN',
            'SVC*HC:99212*50.00*50.00',
            'CLP*' . $claimId . '*1*98.50*88.50**MB*ICN123',
            'NM1*QC*1*SECRETLAST*JANE****MI*MEMBER99',
            'NM1*TT*2*SECOND PAYER*****PI*TP002',
            'SVC*HC:90656*98.50*88.50',
            'DTM*472*20261103',
            'CAS*CO*45*10.00',
            'PLB*1234567893*20261231*WO*5.00',
        ]);
    }

    public static function status(): string
    {
        return self::file('277', [
            'HL*1**20*1',
            'NM1*PR*2*EXAMPLE PAYER*****PI*TP001',
            'TRN*1*BATCH1',
            'HL*2*1*21*1',
            'NM1*41*2*EXAMPLE CLINIC*****46*SUBMITTER',
            'TRN*2*BATCH2',
            'HL*3*2*PT*0',
            'NM1*QC*1*SECRETLAST*JANE****MI*MEMBER99',
            'TRN*2*7-1234',
            'STC*A2:20*20261105*WQ*98.50',
            'REF*1K*ICN123',
            'REF*EA*CHART5',
            'DTP*472*D8*20261103',
            'TRN*2*7-12345',
            'STC*A3:21*20261105*U*50.00',
        ]);
    }

    /**
     * @param list<string> $segments
     */
    public static function file(string $transactionSet, array $segments): string
    {
        return implode("~\n", [
            'ISA*00*          *00*          *ZZ*SENDER         *ZZ*RECEIVER       *261103*1200*^*00501*000000001*0*P*:',
            'GS*HC*SENDER*RECEIVER*20261103*1200*1*X*005010X222A1',
            'ST*' . $transactionSet . '*0001',
            ...$segments,
            'SE*' . (count($segments) + 2) . '*0001',
            'GE*1*1',
            'IEA*1*000000001',
        ]) . "~\n";
    }
}
