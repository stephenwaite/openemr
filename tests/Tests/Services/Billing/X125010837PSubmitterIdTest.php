<?php

/**
 * The submitter ID X125010837P::genX12837P() writes in loop 1000A for a third-party submitter.
 * Upstream has this case in X125010837PTest (openemr/openemr#16093); this branch has no such file.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use OpenEMR\Billing\X125010837P;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;

class X125010837PSubmitterIdTest extends TestCase
{
    private const PID = 99990091;
    private const ENC = 99990191;
    private const PRIMARY = 99990291;
    private const FACILITY = 99990391;
    private const PARTNER = 99990491;
    private const ADDRESS_PRIMARY = 99990591;

    /** The 837P text of the last generate() call, as written. */
    private string $raw = '';

    protected function setUp(): void
    {
        $this->cleanUp();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO facility (id, name, street, city, state, postal_code, phone, attn, federal_ein, facility_npi, pos_code, " .
            "billing_location, accepts_assignment) " .
            "VALUES (?, 'TEST CLINIC', '1 MAIN ST', 'TEST CITY', 'CA', '90210', '2025550100', 'BILLING', '123456789', '1234567893', '11', 1, 1)",
            [self::FACILITY]
        );
        foreach (
            [
                [self::PRIMARY, 'PRIMARY PAYER', 'PP001', self::ADDRESS_PRIMARY, '100 PAYER WAY', 'ALBANY', 'NY', '12207'],
            ] as [$id, $name, $cmsId, $addressId, $street, $city, $state, $zip]
        ) {
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO insurance_companies (id, name, cms_id, ins_type_code) VALUES (?, ?, ?, 2)",
                [$id, $name, $cmsId]
            );
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO addresses (id, line1, city, state, zip, foreign_id) VALUES (?, ?, ?, ?, ?, ?)",
                [$addressId, $street, $city, $state, $zip, $id]
            );
        }
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO patient_data (pid, pubpid, fname, lname, DOB, sex, street, city, state, postal_code, date) " .
            "VALUES (?, ?, 'JANE', 'TESTPATIENT', '1950-01-01', 'Female', '5 ELM ST', 'TEST CITY', 'CA', '90210', NOW())",
            [self::PID, (string) self::PID]
        );
        foreach ([['primary', self::PRIMARY, 'TEST123']] as [$type, $provider, $policy]) {
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO insurance_data (pid, type, provider, policy_number, date, subscriber_relationship, " .
                "subscriber_fname, subscriber_lname, subscriber_DOB, subscriber_sex, subscriber_street, subscriber_city, " .
                "subscriber_state, subscriber_postal_code) " .
                "VALUES (?, ?, ?, ?, '2020-01-01', 'self', 'JANE', 'TESTPATIENT', '1950-01-01', 'Female', '5 ELM ST', " .
                "'TEST CITY', 'CA', '90210')",
                [self::PID, $type, $provider, $policy]
            );
        }
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO form_encounter (pid, encounter, date, reason, facility_id, billing_facility, provider_id, pos_code) " .
            "VALUES (?, ?, '2026-09-01', 'test', ?, ?, 1, 11)",
            [self::PID, self::ENC, self::FACILITY, self::FACILITY]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO billing (date, code_type, code, pid, encounter, provider_id, user, groupname, authorized, " .
            "activity, billed, units, fee, code_text, justify, payer_id) " .
            "VALUES (NOW(), 'ICD10', 'I10', ?, ?, 1, 1, 'Default', 1, 1, 0, 1, 0, 'Hypertension', '', ?), " .
            "(NOW(), 'CPT4', '99213', ?, ?, 1, 1, 'Default', 1, 1, 0, 1, 100.00, 'Office visit', 'ICD10|I10:', ?)",
            [self::PID, self::ENC, self::PRIMARY, self::PID, self::ENC, self::PRIMARY]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO x12_partners (id, name, x12_sender_id, x12_receiver_id, processing_format) " .
            "VALUES (?, 'TEST PARTNER', 'SENDER', 'RECEIVER', 'standard')",
            [self::PARTNER]
        );
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testAThirdPartySubmitterIdHasNoTrailingSpaces(): void
    {
        // A billing facility filing under an SSN, with a submitter name on the X12 partner, names
        // that submitter in loop 1000A with the partner's sender ID. The ISA carries the ID padded
        // to 15 characters; NM109 must not, or the receiver's 999 rejects the file (IK4*9*67*6).
        $globals = OEGlobalsBag::getInstance();
        $before = $globals->getBoolean('gen_x12_based_on_ins_co');
        $globals->set('gen_x12_based_on_ins_co', true);
        QueryUtils::sqlStatementThrowException("UPDATE facility SET tax_id_type = 'SY' WHERE id = ?", [self::FACILITY]);
        QueryUtils::sqlStatementThrowException(
            "UPDATE x12_partners SET x12_submitter_name = 'TEST BILLING SERVICE' WHERE id = ?",
            [self::PARTNER]
        );
        try {
            $this->generate();
        } finally {
            $globals->set('gen_x12_based_on_ins_co', $before);
        }

        $this->assertStringContainsString("NM1*41*2*TEST BILLING SERVICE*****46*SENDER~", $this->raw);
        // The interchange header still carries the padded ID.
        $this->assertStringContainsString('*ZZ*SENDER         *', $this->raw);
    }

    private function generate(): void
    {
        $log = '';
        $hlCount = 1;
        $edicount = 0;
        $out = X125010837P::genX12837P(self::PID, self::ENC, self::PARTNER, $log, false, true, $hlCount, $edicount);
        $this->assertIsString($out);
        $this->raw = $out;
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM billing WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM forms WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM insurance_data WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM addresses WHERE id = ?', [self::ADDRESS_PRIMARY]);
        QueryUtils::sqlStatementThrowException('DELETE FROM insurance_companies WHERE id = ?', [self::PRIMARY]);
        QueryUtils::sqlStatementThrowException('DELETE FROM facility WHERE id = ?', [self::FACILITY]);
        QueryUtils::sqlStatementThrowException('DELETE FROM x12_partners WHERE id = ?', [self::PARTNER]);
    }
}
