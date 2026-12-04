<?php

/**
 * Reads a posted charge's referring provider from the row Gifford sent.
 *
 * One encounter can hold the charges of several Gifford visits of a day, each referred
 * by its own provider. The encounter names one referring provider, so the others are
 * read here, per charge, when the claim is generated.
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
    public function ofBillingLine(int $billingId): ?LineProvider
    {
        $json = QueryUtils::fetchSingleValue(
            'SELECT `raw_json` FROM `gifford_charge_line` WHERE `billing_id` = ? AND `status` = ? ORDER BY `id` DESC LIMIT 1',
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
        $user = QueryUtils::querySingleRow(
            'SELECT `lname`, `fname`, `mname`, `street`, `city`, `state`, `zip` FROM `users` WHERE `npi` = ?'
            . ' ORDER BY `active` DESC, `authorized` DESC, `id` LIMIT 1',
            [$npi]
        );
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

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
