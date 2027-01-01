<?php

/**
 * Holds Gifford claims back from the CMS module's nightly claims run.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Billing;

use Cmsvt\OpenEMR\Modules\Customizations\Billing\Nightly\ClaimHoldsEvent;
use Cmsvt\OpenEMR\Modules\Customizations\Billing\Nightly\UnbilledClaim;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Dx\DxRule;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Stage\LineStatus;
use OpenEMR\Common\Database\QueryUtils;

final readonly class NightlyClaimHolds
{
    /** ClaimHoldsEvent::EVENT_NAME, written out: the CMS module may be off. */
    public const EVENT_NAME = 'cmsvt.nightly_claims.holds';

    public function apply(ClaimHoldsEvent $event): void
    {
        $waiting = $this->daysWithWaitingLines();
        $billed = $this->otherVisitsBilledThatDay();
        foreach ($event->claims as $claim) {
            foreach (self::reasons($claim) as $reason) {
                $event->hold($claim, $reason);
            }
            if (isset($waiting[$claim->pid . '|' . $claim->day])) {
                $event->hold($claim, 'a Gifford line of the same day is not posted');
            }
            if (isset($billed[$claim->key()])) {
                $event->hold($claim, 'another visit that day is already billed');
            }
        }
    }

    /**
     * The reasons the claim itself gives.
     *
     * @return list<string>
     */
    public static function reasons(UnbilledClaim $claim): array
    {
        $reasons = [];
        if ($claim->payer !== null && stripos($claim->payer->companyName, 'GENERIC') === 0) {
            $reasons[] = 'generic payer';
        }
        if (in_array(DxRule::LUNG_SCREENING_CPT, $claim->codes, true)) {
            $codes = array_map(
                static fn (string $code): string => str_replace('.', '', strtoupper($code)),
                $claim->diagnoses
            );
            if (preg_grep('/^(Z87891|F1721\d)$/', $codes) === []) {
                $reasons[] = 'lung screening without a smoking status';
            }
        }

        return $reasons;
    }

    /**
     * Patients and days with a line still held or staged: posted later, it would go out as a
     * second claim. A line not posted has no patient yet, so its record number finds them.
     *
     * @return array<string, true> pid|day => true
     */
    private function daysWithWaitingLines(): array
    {
        return self::keys(QueryUtils::fetchRecords(
            "SELECT DISTINCT CONCAT(posted.`pid`, '|', waiting.`date_of_service`) AS k"
            . " FROM `gifford_charge_line` waiting"
            . " JOIN `gifford_charge_line` posted ON posted.`mrn` = waiting.`mrn` AND posted.`status` = ? AND posted.`pid` IS NOT NULL"
            . " WHERE waiting.`status` IN (?, ?) AND waiting.`mrn` <> '' AND waiting.`date_of_service` IS NOT NULL",
            [LineStatus::Posted->value, LineStatus::Held->value, LineStatus::Staged->value]
        ));
    }

    /**
     * Gifford visits with an unbilled line whose patient has another visit that day billed.
     *
     * @return array<string, true> UnbilledClaim::key() => true
     */
    private function otherVisitsBilledThatDay(): array
    {
        return self::keys(QueryUtils::fetchRecords(
            "SELECT DISTINCT CONCAT(fe.`pid`, '-', fe.`encounter`) AS k"
            . " FROM `gifford_charge_line` g"
            . " JOIN `form_encounter` fe ON fe.`pid` = g.`pid` AND fe.`encounter` = g.`encounter`"
            . " JOIN `billing` b ON b.`pid` = fe.`pid` AND b.`encounter` = fe.`encounter` AND b.`activity` = 1 AND b.`billed` = 0"
            . " JOIN `form_encounter` other ON other.`pid` = fe.`pid` AND other.`encounter` <> fe.`encounter` AND DATE(other.`date`) = DATE(fe.`date`)"
            . " JOIN `billing` ob ON ob.`pid` = other.`pid` AND ob.`encounter` = other.`encounter` AND ob.`activity` = 1 AND ob.`billed` = 1"
            . " AND ob.`code_type` IN ('CPT4', 'HCPCS')"
            . " WHERE g.`status` = ?",
            [LineStatus::Posted->value]
        ));
    }

    /**
     * @param array<array<mixed>> $rows
     * @return array<string, true>
     */
    private static function keys(array $rows): array
    {
        $keys = [];
        foreach ($rows as $row) {
            if (is_string($row['k'] ?? null)) {
                $keys[$row['k']] = true;
            }
        }

        return $keys;
    }
}
