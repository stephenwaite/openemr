<?php

/**
 * What Gifford sent with a charge line about the patient, the visit and the insurance,
 * for the review pages: a patient whose lines are all held has no chart on the site yet,
 * so this is the only place a coder can see it. Values are as Gifford sent them; a blank
 * one is left out, and a section with nothing in it is too.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Review;

final readonly class GiffordDetails
{
    /** Policies a row can carry: ins1_ to ins3_. */
    private const POLICIES = 3;

    /**
     * @param array<string, array<string, string>> $sections title => (label => value), in order
     */
    public function __construct(public array $sections)
    {
    }

    /**
     * The details in a line's saved row, or null when the row has none of them.
     *
     * @param array<string, string> $raw
     */
    public static function fromRaw(array $raw): ?self
    {
        $value = static fn (string $column): string => trim($raw[$column] ?? '');
        $join = static fn (string $separator, string ...$parts): string => implode($separator, array_filter(array_map(trim(...), $parts), static fn (string $p): bool => $p !== ''));
        $provider = static fn (string $name, string $npi): string => $join(' ', $value($name), $value($npi) === '' ? '' : 'NPI ' . $value($npi));

        $sections = [
            'Patient' => [
                'Name' => $join(', ', $value('pat_last'), $value('pat_first')),
                'MRN' => $value('pat_mrn'),
                'Date of birth' => $value('pat_dob'),
                'Sex' => $value('pat_sex'),
                'Address' => $join(', ', $value('pat_addr1'), $value('pat_addr2'), $value('pat_city'), $join(' ', $value('pat_state'), $value('pat_zip'))),
                'Phone' => $value('pat_phone'),
                'Email' => $value('pat_email'),
                'Guarantor' => $join(', ', $value('guar_last'), $value('guar_first')),
                'Employer' => $value('emp_name'),
            ],
            'Visit' => [
                'Visit number' => $value('encounter_num'),
                'Admitted' => $value('enc_admit_date'),
                'Discharged' => $value('enc_discharge_date'),
                'Place of service' => $value('chg_pos'),
                'Location' => $join(' / ', $value('chg_location'), $value('chg_dept')),
                'Ordering provider' => $provider('prov_ref_name', 'prov_ref_npi'),
                'Reading provider' => $provider('prov_rend_name', 'prov_rend_npi'),
                'Diagnoses sent' => $join(', ', ...explode(',', $value('enc_dx_codes'))),
                'Reason for exam' => $value('chg_clinical'),
                'Authorization number' => $value('enc_auth_num'),
                'Accident date' => $value('enc_accident_date'),
                'Work related' => $value('enc_workcomp'),
                'Comment' => $value('chg_comment'),
            ],
        ];
        for ($n = 1; $n <= self::POLICIES; $n++) {
            $p = static fn (string $field): string => $value("ins{$n}_$field");
            $rank = $p('rank') !== '' ? $p('rank') : (string) $n;
            $sections['Insurance ' . $rank] = [
                'Payer' => $join(' ', $p('payer_name'), $p('mnemonic') === '' ? '' : '(' . $p('mnemonic') . ')'),
                'Member ID' => $p('member_id'),
                'Group' => $join(' ', $p('group_num'), $p('group_name')),
                'Subscriber' => $join(', ', $p('sub_name'), $p('sub_dob'), $p('sub_gender')),
                'Relationship' => $p('relate'),
            ];
        }

        $kept = [];
        foreach ($sections as $title => $rows) {
            $rows = array_filter($rows, static fn (string $v): bool => $v !== '');
            if ($rows !== []) {
                $kept[$title] = $rows;
            }
        }

        return $kept === [] ? null : new self($kept);
    }
}
