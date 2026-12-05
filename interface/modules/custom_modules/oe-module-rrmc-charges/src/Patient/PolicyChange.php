<?php

/**
 * Decides what step 3 does when the charge file's policy is not the one the
 * patient has on file.
 *
 * 7.0.2 started every policy on January 1, so a second change in a year met
 * OpenEMR's rule against two policies with one start date and was refused, at
 * every visit, while a policy with an older start was ended and replaced even
 * when the difference was a correction made in OpenEMR. Now:
 *
 * - RRMC sent the same as in its last file (the account file remembers it):
 *   the policy on file was changed here, by staff, and stays.
 * - RRMC sent something new: the policy on file ends the day before the
 *   patient's first date of service in this file and the new one starts on
 *   that date, the one day the new insurance is known to have been shown.
 * - The account file cannot tell (no earlier row, or a secondary whose policy
 *   number 7.0.2 saved wrongly): the policy stays and the biller is told.
 * - The date of service is on or before the start of the policy on file:
 *   nothing can be added, and the biller is told.
 *
 * A patient's first policy of a type still starts January 1 of this year.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\RrmcCharges\Patient;

final class PolicyChange
{
    public const SAME_START = 'Insurance has same start date which is not allowed by OpenEMR';
    public const STARTS_LATER = 'Insurance on file starts after the date of service';
    public const NO_SERVICE_DATE = 'No date of service to start the new insurance on';

    /**
     * @param ?array<mixed> $current the patient's current policy of this type (an insurance_data row)
     * @param ?bool $sentBefore whether RRMC's last file had this same policy; null when the account file cannot tell
     * @param ?\DateTimeImmutable $firstService the patient's earliest date of service in this file
     */
    public static function decide(
        ?array $current,
        int $companyId,
        string $policyNumber,
        string $groupNumber,
        ?bool $sentBefore,
        ?\DateTimeImmutable $firstService,
        \DateTimeImmutable $today,
    ): PolicyDecision {
        if ($current === null) {
            return new PolicyDecision(PolicyAction::Add, $today->setDate((int) $today->format('Y'), 1, 1)->setTime(0, 0));
        }
        if (PolicyMatch::same($current, $companyId, $policyNumber, $groupNumber)) {
            return new PolicyDecision(PolicyAction::Leave);
        }
        if ($sentBefore === null) {
            return new PolicyDecision(PolicyAction::LeaveUnsure);
        }
        if ($sentBefore) {
            return new PolicyDecision(PolicyAction::LeaveEdited);
        }
        if ($firstService === null) {
            return new PolicyDecision(PolicyAction::Refuse, reason: self::NO_SERVICE_DATE);
        }
        $start = $firstService->setTime(0, 0);
        $onFile = self::date($current['date'] ?? null);
        if ($onFile !== null && $onFile == $start) {
            return new PolicyDecision(PolicyAction::Refuse, reason: self::SAME_START);
        }
        if ($onFile !== null && $onFile > $start) {
            return new PolicyDecision(PolicyAction::Refuse, reason: self::STARTS_LATER);
        }
        return new PolicyDecision(PolicyAction::Replace, $start, $start->modify('-1 day'));
    }

    /** A policy's start date; null for none (blank or 0000-00-00). */
    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10));
        return $date === false || $date->format('Y-m-d') !== substr($value, 0, 10) ? null : $date;
    }
}
