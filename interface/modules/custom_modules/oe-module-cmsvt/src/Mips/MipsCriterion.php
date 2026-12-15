<?php

/**
 * One reported criterion of a measure (a numerator): its quality data codes and
 * the rule that turns a patient's codes into one status, or, for a visit measure,
 * each eligible visit's codes into that visit's status.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\Customizations\Mips;

final readonly class MipsCriterion
{
    /**
     * @param list<MipsStatus> $statuses one per code; for BestCode, in priority order
     * @param bool $mostRecent true: the latest code counts (conflicting codes on that
     *                         encounter are flagged); false: the first status in
     *                         $statuses that the patient has a code for wins
     * @param bool $inverse lower performance rate is better
     * @param ?MipsStatus $absent the status of a patient with none of the codes,
     *                            when that counts (e.g. as Not Met); null: Not Reported
     * @param bool $perVisit each eligible visit is its own case (MipsPatient::$visitStatuses),
     *                       counted and rated per visit instead of per patient
     */
    public function __construct(
        public string $key,
        public string $label,
        public array $statuses,
        public bool $mostRecent = false,
        public bool $inverse = false,
        public ?MipsStatus $absent = null,
        public bool $perVisit = false,
    ) {
    }

    /**
     * @return list<string>
     */
    public function codes(): array
    {
        return array_map(static fn(MipsStatus $s): string => $s->code, $this->statuses);
    }

    /**
     * Every status this criterion can report, in display order.
     *
     * @return list<MipsStatus>
     */
    public function allStatuses(): array
    {
        $all = $this->statuses;
        if ($this->mostRecent || $this->perVisit) {
            $all[] = MipsStatus::conflicting();
        }
        $all[] = $this->absent ?? MipsStatus::notReported();
        return $all;
    }

    /**
     * @param list<MipsCodeEntry> $entries the patient's codes in the performance period, oldest first
     */
    public function status(array $entries): MipsStatus
    {
        $codes = $this->codes();
        $mine = array_values(array_filter($entries, static fn(MipsCodeEntry $e): bool => in_array($e->code, $codes, true)));
        if ($mine === []) {
            return $this->absent ?? MipsStatus::notReported();
        }
        if ($this->mostRecent) {
            $last = $mine[count($mine) - 1];
            $onLast = array_unique(array_map(
                static fn(MipsCodeEntry $e): string => $e->code,
                array_filter($mine, static fn(MipsCodeEntry $e): bool => $e->encounter === $last->encounter)
            ));
            return count($onLast) > 1 ? MipsStatus::conflicting() : $this->statusFor($last->code);
        }
        $have = array_map(static fn(MipsCodeEntry $e): string => $e->code, $mine);
        foreach ($this->statuses as $status) {
            if (in_array($status->code, $have, true)) {
                return $status;
            }
        }
        return MipsStatus::notReported();
    }

    /**
     * The status of one visit from the codes on its fee sheet: none of the codes is
     * Not Reported (or $absent), two different ones are conflicting.
     *
     * @param list<MipsCodeEntry> $entries codes on that visit
     */
    public function visitStatus(array $entries): MipsStatus
    {
        $codes = $this->codes();
        $found = array_values(array_unique(array_map(
            static fn(MipsCodeEntry $e): string => $e->code,
            array_filter($entries, static fn(MipsCodeEntry $e): bool => in_array($e->code, $codes, true))
        )));
        if ($found === []) {
            return $this->absent ?? MipsStatus::notReported();
        }
        return count($found) > 1 ? MipsStatus::conflicting() : $this->statusFor($found[0]);
    }

    /**
     * One status summing up a patient's visit statuses, e.g. "2 Met (M1197), 1 Not
     * Reported". Its role is the worst one: Missing, then Not Met, Exception, Met.
     *
     * @param array<int, MipsStatus> $visits encounter => status
     */
    public function visitSummary(array $visits, string $none): MipsStatus
    {
        if ($visits === []) {
            return new MipsStatus($none, MipsRole::Exception);
        }
        $counts = [];
        $roles = [];
        foreach ($this->allStatuses() as $status) {
            $counts[$status->label] = 0;
        }
        foreach ($visits as $status) {
            $counts[$status->label] = ($counts[$status->label] ?? 0) + 1;
            $roles[$status->role->name] = $status->role;
        }
        $parts = [];
        foreach ($counts as $label => $count) {
            if ($count > 0) {
                $parts[] = $count . ' ' . $label;
            }
        }
        $role = $roles['Missing'] ?? $roles['NotMet'] ?? $roles['Exception'] ?? MipsRole::Met;
        return new MipsStatus(implode(', ', $parts), $role);
    }

    private function statusFor(string $code): MipsStatus
    {
        foreach ($this->statuses as $status) {
            if ($status->code === $code) {
                return $status;
            }
        }
        return MipsStatus::notReported();
    }
}
