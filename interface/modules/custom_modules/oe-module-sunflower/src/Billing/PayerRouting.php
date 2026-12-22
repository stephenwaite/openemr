<?php

/**
 * Billing Manager warnings for Sunflower Health Plan's 2027 split of eye care
 * claims: from the start date (claims sent on or after it, whatever the date
 * of service), medical eye care by the ophthalmologists goes to the medical
 * plan, and routine vision by them and everything by the optometrists goes to
 * the vision plan. Warnings only; nothing is changed on the claim.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\Sunflower\Billing;

use Cmsvt\OpenEMR\Modules\Sunflower\Globals\SunflowerGlobals;
use DateTimeImmutable;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Billing\BillingManagerPayerWarningsEvent;

final readonly class PayerRouting
{
    public function __construct(private OEGlobalsBag $globals, private DateTimeImmutable $today)
    {
    }

    public function apply(BillingManagerPayerWarningsEvent $event): void
    {
        $start = $this->globals->getString(SunflowerGlobals::ROUTING_START_DATE);
        if ($start === '' || $this->today->format('Y-m-d') < $start) {
            return;
        }
        $medicalPlans = $this->ids(SunflowerGlobals::ROUTING_MEDICAL_INSURANCE_IDS);
        $visionPlans = $this->ids(SunflowerGlobals::ROUTING_VISION_INSURANCE_IDS);
        if ($medicalPlans === [] || $visionPlans === []) {
            return;
        }

        $provider = $this->encounterProvider($event->pid, $event->encounter);
        $isOptometrist = in_array($provider, $this->ids(SunflowerGlobals::ROUTING_OPTOMETRIST_IDS), true);
        $isOphthalmologist = in_array($provider, $this->ids(SunflowerGlobals::ROUTING_OPHTHALMOLOGIST_IDS), true);
        if (!$isOptometrist && !$isOphthalmologist) {
            return;
        }
        [$procedures, $diagnoses] = $this->codes($event->pid, $event->encounter);
        $medicalName = $this->planName($medicalPlans[0]);
        $visionName = $this->planName($visionPlans[0]);

        foreach ($event->insuranceCompanyIds as $plan) {
            $toMedical = in_array($plan, $medicalPlans, true);
            $toVision = in_array($plan, $visionPlans, true);
            if ($isOptometrist) {
                if ($toMedical) {
                    $event->addWarning($plan, sprintf(xl('Optometry claims go to %s.'), $visionName));
                }
                continue;
            }
            $routine = $this->isRoutine($procedures, $diagnoses);
            if ($toMedical && $routine) {
                $event->addWarning($plan, sprintf(xl('Routine vision goes to %s.'), $visionName));
            }
            if ($toVision && !$routine && $procedures !== []) {
                $event->addWarning($plan, sprintf(xl('Medical eye care goes to %s.'), $medicalName));
            }
            if ($toMedical && !$routine) {
                $leaveOff = self::matching($procedures, $this->list(SunflowerGlobals::ROUTING_MEDICAL_LEAVE_OFF_CODES));
                if ($leaveOff !== []) {
                    $event->addWarning($plan, sprintf(
                        xl('Leave %1$s off a %2$s claim; it can get the claim rejected.'),
                        implode(', ', $leaveOff),
                        $medicalName
                    ));
                }
            }
        }
    }

    /**
     * Routine when every procedure and every diagnosis is a routine one.
     *
     * @param list<string> $procedures
     * @param list<string> $diagnoses
     */
    private function isRoutine(array $procedures, array $diagnoses): bool
    {
        if ($procedures === []) {
            return false;
        }
        $routineProcedures = $this->list(SunflowerGlobals::ROUTING_ROUTINE_PROCEDURE_CODES);
        $routineDiagnoses = $this->list(SunflowerGlobals::ROUTING_ROUTINE_DIAGNOSIS_CODES);
        return count(self::matching($procedures, $routineProcedures)) === count($procedures)
            && count(self::matching($diagnoses, $routineDiagnoses)) === count($diagnoses);
    }

    /**
     * The codes that match a list entry: a code, or a prefix ending in "*". Dots are ignored.
     *
     * @param list<string> $codes
     * @param list<string> $patterns
     * @return list<string>
     */
    private static function matching(array $codes, array $patterns): array
    {
        $found = [];
        foreach ($codes as $code) {
            $plain = str_replace('.', '', strtoupper($code));
            foreach ($patterns as $pattern) {
                $plainPattern = str_replace('.', '', $pattern);
                $matches = str_ends_with($plainPattern, '*')
                    ? str_starts_with($plain, substr($plainPattern, 0, -1))
                    : $plain === $plainPattern;
                if ($matches) {
                    $found[] = $code;
                    break;
                }
            }
        }
        return $found;
    }

    /**
     * The encounter's procedure codes (CPT4, HCPCS) and diagnoses (ICD10) on active billing lines.
     *
     * @return array{list<string>, list<string>}
     */
    private function codes(int $pid, int $encounter): array
    {
        $rows = QueryUtils::fetchRecords(
            "SELECT code_type, code FROM billing WHERE pid = ? AND encounter = ? AND activity = 1 AND code <> ''",
            [$pid, $encounter]
        );
        $procedures = [];
        $diagnoses = [];
        foreach ($rows as $row) {
            $type = is_string($row['code_type'] ?? null) ? $row['code_type'] : '';
            $code = is_string($row['code'] ?? null) ? $row['code'] : '';
            if (in_array($type, ['CPT4', 'HCPCS'], true)) {
                $procedures[] = $code;
            } elseif ($type === 'ICD10') {
                $diagnoses[] = $code;
            }
        }
        return [array_values(array_unique($procedures)), array_values(array_unique($diagnoses))];
    }

    private function encounterProvider(int $pid, int $encounter): int
    {
        $provider = QueryUtils::fetchSingleValue(
            'SELECT provider_id FROM form_encounter WHERE pid = ? AND encounter = ?',
            'provider_id',
            [$pid, $encounter]
        );
        return is_numeric($provider) ? (int) $provider : 0;
    }

    private function planName(int $insuranceCompanyId): string
    {
        $row = QueryUtils::querySingleRow('SELECT name, cms_id FROM insurance_companies WHERE id = ?', [$insuranceCompanyId]);
        $name = is_array($row) && is_string($row['name'] ?? null) ? $row['name'] : '';
        $payerId = is_array($row) && is_string($row['cms_id'] ?? null) ? $row['cms_id'] : '';
        return $payerId === '' ? $name : sprintf('%s (%s %s)', $name, xl('payer ID'), $payerId);
    }

    /**
     * @return list<int>
     */
    private function ids(string $global): array
    {
        return array_values(array_map(intval(...), array_filter($this->list($global), is_numeric(...))));
    }

    /**
     * @return list<string>
     */
    private function list(string $global): array
    {
        $parts = preg_split('/[\s,]+/', strtoupper($this->globals->getString($global)), -1, PREG_SPLIT_NO_EMPTY);
        return $parts === false ? [] : $parts;
    }
}
