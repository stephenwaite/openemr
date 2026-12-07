<?php

/**
 * A Medicare supplement sent as the primary payer. BCBSVT's supplement members have a member
 * id starting ZIBV, and a supplement pays after Medicare; Gifford's registration sometimes
 * lists it first, with Medicare second or not at all. A visit like that is held for a person.
 * Posted anyway, it posts with Medicare as primary and the supplement as secondary when the
 * file sent Medicare, and as sent when it did not (the person adds Medicare ahead of it).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Post;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Model\PolicyRecord;

final readonly class SupplementFirst
{
    /** The start of the problem a visit with a supplement as primary is held with. */
    public const PREFIX = 'supplement first:';

    private const SUPPLEMENT_MEMBER_PREFIXES = ['ZIBV'];

    /**
     * The problem a visit with these policies is held with; null when its primary is not a
     * supplement.
     *
     * @param list<PolicyRecord> $policies
     * @param callable(PolicyRecord): bool $isMedicare whether the policy is billed to Medicare
     */
    public static function problem(array $policies, callable $isMedicare): ?string
    {
        $primary = self::ofRank($policies, 1);
        if ($primary === null || !self::isSupplement($primary)) {
            return null;
        }
        $medicare = self::medicare($policies, $isMedicare);

        return $medicare === null
            ? sprintf(
                '%s %s member %s (%s) is a Medicare supplement sent as the primary, and the file has no Medicare; post it anyway, then add Medicare ahead of it on the patient\'s insurance, or skip it',
                self::PREFIX,
                strtoupper(trim($primary->payerMnemonic)),
                $primary->memberId,
                $primary->payerName
            )
            : sprintf(
                '%s %s member %s (%s) is a Medicare supplement sent as the primary, with Medicare (%s) as payer %d; post it anyway to post it with Medicare first, or skip it',
                self::PREFIX,
                strtoupper(trim($primary->payerMnemonic)),
                $primary->memberId,
                $primary->payerName,
                strtoupper(trim($medicare->payerMnemonic)),
                $medicare->rank
            );
    }

    /**
     * The policies with Medicare first and the supplement in Medicare's place, when the primary
     * is a supplement and the file sent Medicare; otherwise as they are.
     *
     * @param list<PolicyRecord> $policies
     * @param callable(PolicyRecord): bool $isMedicare whether the policy is billed to Medicare
     * @return list<PolicyRecord>
     */
    public static function medicareFirst(array $policies, callable $isMedicare): array
    {
        $primary = self::ofRank($policies, 1);
        $medicare = self::medicare($policies, $isMedicare);
        if ($primary === null || $medicare === null || !self::isSupplement($primary)) {
            return $policies;
        }
        $swapped = array_map(
            static fn (PolicyRecord $p): PolicyRecord => match (true) {
                $p === $primary => self::withRank($p, $medicare->rank),
                $p === $medicare => self::withRank($p, 1),
                default => $p,
            },
            $policies
        );
        usort($swapped, static fn (PolicyRecord $a, PolicyRecord $b): int => $a->rank <=> $b->rank);

        return $swapped;
    }

    private static function isSupplement(PolicyRecord $policy): bool
    {
        $member = strtoupper(trim($policy->memberId));
        foreach (self::SUPPLEMENT_MEMBER_PREFIXES as $prefix) {
            if (str_starts_with($member, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<PolicyRecord> $policies
     * @param callable(PolicyRecord): bool $isMedicare
     */
    private static function medicare(array $policies, callable $isMedicare): ?PolicyRecord
    {
        foreach ($policies as $p) {
            if ($p->rank > 1 && $isMedicare($p)) {
                return $p;
            }
        }

        return null;
    }

    /**
     * @param list<PolicyRecord> $policies
     */
    private static function ofRank(array $policies, int $rank): ?PolicyRecord
    {
        foreach ($policies as $p) {
            if ($p->rank === $rank) {
                return $p;
            }
        }

        return null;
    }

    private static function withRank(PolicyRecord $p, int $rank): PolicyRecord
    {
        return new PolicyRecord(
            $rank,
            $p->payerMnemonic,
            $p->payerName,
            $p->memberId,
            $p->groupNumber,
            $p->groupName,
            $p->subscriberLastName,
            $p->subscriberFirstName,
            $p->subscriberDateOfBirth,
            $p->subscriberSex,
            $p->relationship,
            $p->payerAddress,
        );
    }
}
