<?php

/**
 * A patient's current primary insurance in OpenEMR, by MRN (pubpid), as 7.0.2
 * read it: the newest primary policy of the patient with that pubpid.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2024-2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\RrmcCharges\Lookup;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\InsuranceService;

final readonly class DatabasePatientInsuranceHistory implements PatientInsuranceHistory
{
    public function __construct(private InsuranceService $insurance)
    {
    }

    public function currentPrimary(string $pubpid): ?PriorPrimary
    {
        $patient = QueryUtils::querySingleRow('SELECT `id`, `pid` FROM `patient_data` WHERE `pubpid` = ? LIMIT 1', [$pubpid], false);
        if ($patient === false || !is_numeric($patient['id'] ?? null) || !is_numeric($patient['pid'] ?? null)) {
            return null;
        }
        $provider = $this->currentProvider((int) $patient['pid'], 'primary');
        return new PriorPrimary((int) $patient['id'], is_scalar($provider) ? (string) $provider : '');
    }

    public function currentSecondary(string $pubpid): ?int
    {
        $patient = QueryUtils::querySingleRow('SELECT `pid` FROM `patient_data` WHERE `pubpid` = ? LIMIT 1', [$pubpid], false);
        if ($patient === false || !is_numeric($patient['pid'] ?? null)) {
            return null;
        }
        $provider = $this->currentProvider((int) $patient['pid'], 'secondary');
        return is_numeric($provider) && (int) $provider > 0 ? (int) $provider : null;
    }

    private function currentProvider(int $pid, string $type): mixed
    {
        $policies = $this->insurance->getPoliciesOrganizedByTypeForPatientPid($pid);
        $ofType = is_array($policies) ? ($policies[$type] ?? null) : null;
        $current = is_array($ofType) ? ($ofType['current'] ?? null) : null;
        return is_array($current) ? ($current['provider'] ?? null) : null;
    }
}
