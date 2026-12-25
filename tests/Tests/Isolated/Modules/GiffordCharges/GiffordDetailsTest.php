<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\GiffordCharges;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Review\GiffordDetails;
use PHPUnit\Framework\TestCase;

final class GiffordDetailsTest extends TestCase
{
    public function testItGroupsWhatGiffordSentAndLeavesOutBlanks(): void
    {
        $details = GiffordDetails::fromRaw([
            'pat_last' => 'Testpatient',
            'pat_first' => 'Ann',
            'pat_mrn' => 'M100',
            'pat_dob' => '03/25/1964',
            'pat_sex' => 'F',
            'pat_addr1' => '1 Main St',
            'pat_addr2' => '',
            'pat_city' => 'Randolph',
            'pat_state' => 'VT',
            'pat_zip' => '05060',
            'pat_phone' => ' ',
            'encounter_num' => 'GH-1',
            'chg_pos' => '22',
            'prov_ref_name' => 'Sender, Sue',
            'prov_ref_npi' => '1234567893',
            'prov_rend_name' => 'Reader, Ray',
            'prov_rend_npi' => '',
            'enc_dx_codes' => 'I50.20, Z95.811',
            'ins1_rank' => '1',
            'ins1_mnemonic' => 'MCR-AB',
            'ins1_payer_name' => 'MEDICARE',
            'ins1_member_id' => '1EG4TE5MK73',
            'ins1_sub_name' => 'Testpatient, Ann',
            'ins1_relate' => '18',
            'ins2_mnemonic' => '',
            'report_text' => 'not a detail',
        ]);

        $this->assertNotNull($details);
        $this->assertSame(['Patient', 'Visit', 'Insurance 1'], array_keys($details->sections), 'no second policy: no section');
        $this->assertSame([
            'Name' => 'Testpatient, Ann',
            'MRN' => 'M100',
            'Date of birth' => '03/25/1964',
            'Sex' => 'F',
            'Address' => '1 Main St, Randolph, VT 05060',
        ], $details->sections['Patient'], 'a blank phone is left out');
        $this->assertSame([
            'Visit number' => 'GH-1',
            'Place of service' => '22',
            'Ordering provider' => 'Sender, Sue NPI 1234567893',
            'Reading provider' => 'Reader, Ray',
            'Diagnoses sent' => 'I50.20, Z95.811',
        ], $details->sections['Visit']);
        $this->assertSame([
            'Payer' => 'MEDICARE (MCR-AB)',
            'Member ID' => '1EG4TE5MK73',
            'Subscriber' => 'Testpatient, Ann',
            'Relationship' => '18',
        ], $details->sections['Insurance 1']);
    }

    public function testARowWithNoDetailsHasNone(): void
    {
        $this->assertNull(GiffordDetails::fromRaw(['report_text' => 'a report alone', 'pat_phone' => '']));
    }
}
