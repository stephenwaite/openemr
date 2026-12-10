<?php

/**
 * Reads a posted charge's referring provider from the row Gifford sent.
 *
 * One encounter can hold the charges of several Gifford visits of a day, each referred
 * by its own provider. The encounter names one referring provider, so the others are
 * read here, per charge, when the claim is generated. One instance serves a whole batch:
 * each charge and each NPI is looked up once, though the 837 asks for both the referring
 * and the ordering provider of every line.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Billing;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Parse\GiffordValues;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Stage\LineStatus;
use OpenEMR\Billing\X12\LineProvider;
use OpenEMR\Common\Database\QueryUtils;

final class PostedLineReferrers implements LineReferrers
{
    /** @var array<int, ?LineProvider> */
    private array $byBillingId = [];

    /** @var array<string, ?array<mixed>> */
    private array $usersByNpi = [];

    public function ofBillingLine(int $billingId): ?LineProvider
    {
        if (!array_key_exists($billingId, $this->byBillingId)) {
            $this->byBillingId[$billingId] = $this->lookUp($billingId);
        }
        return $this->byBillingId[$billingId];
    }

    private function lookUp(int $billingId): ?LineProvider
    {
        // Only a charge on another visit's encounter: the encounter's own visit follows the
        // referring provider on the encounter, which a person may have corrected since.
        $json = QueryUtils::fetchSingleValue(
            'SELECT l.`raw_json` FROM `gifford_charge_line` AS l'
            . ' JOIN `form_encounter` AS e ON e.`pid` = l.`pid` AND e.`encounter` = l.`encounter`'
            . " WHERE l.`billing_id` = ? AND l.`status` = ? AND COALESCE(e.`external_id`, '') <> l.`visit_number`"
            . ' ORDER BY l.`id` DESC LIMIT 1',
            'raw_json',
            [$billingId, LineStatus::Posted->value]
        );
        $raw = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($raw)) {
            return null;
        }
        $npi = self::text($raw['prov_ref_npi'] ?? null);
        if (preg_match('/^\d{10}$/', $npi) !== 1) {
            return null;
        }
        // The user the import names as referring provider for this NPI (SiteWriter::referringProvider).
        $user = $this->userWithNpi($npi);
        if (is_array($user) && self::text($user['lname'] ?? null) !== '') {
            return new LineProvider(
                self::text($user['lname'] ?? null),
                self::text($user['fname'] ?? null),
                $npi,
                self::text($user['mname'] ?? null),
                self::text($user['street'] ?? null),
                self::text($user['city'] ?? null),
                self::text($user['state'] ?? null),
                self::text($user['zip'] ?? null),
            );
        }
        [$last, $first] = GiffordValues::lastFirst(self::text($raw['prov_ref_name'] ?? null));

        return $last === '' ? null : new LineProvider($last, $first, $npi);
    }

    /**
     * @return ?array<mixed>
     */
    private function userWithNpi(string $npi): ?array
    {
        if (!array_key_exists($npi, $this->usersByNpi)) {
            $row = QueryUtils::querySingleRow(
                'SELECT `lname`, `fname`, `mname`, `street`, `city`, `state`, `zip` FROM `users` WHERE `npi` = ?'
                . ' ORDER BY `active` DESC, `authorized` DESC, `id` LIMIT 1',
                [$npi]
            );
            $this->usersByNpi[$npi] = is_array($row) ? $row : null;
        }
        return $this->usersByNpi[$npi];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
