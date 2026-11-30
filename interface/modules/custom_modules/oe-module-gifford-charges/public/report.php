<?php

/**
 * The radiology reports of a posted Gifford encounter, laid out to print: opened from the
 * Radiology Report link on the encounter page, for a payer that asks for the report.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../../globals.php';

use Cmsvt\OpenEMR\Modules\GiffordCharges\Review\EncounterReports;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Http\CurrentRequest;
use Twig\Loader\FilesystemLoader;

if (!AclMain::aclCheckCore('acct', 'bill')) {
    AccessDeniedHelper::denyWithTemplate('ACL check failed for acct/bill: Gifford Radiology Report', xl('Radiology Report'));
}

$query = CurrentRequest::get()->query;
$pid = $query->getInt('pid');
$encounter = $query->getInt('encounter');
$reports = new EncounterReports();

$twig = ServiceContainer::getTwig();
$loader = $twig->getLoader();
if (!$loader instanceof FilesystemLoader) {
    throw new RuntimeException('Unexpected Twig loader');
}
$loader->addPath(__DIR__ . '/../templates', 'gifford');
echo $twig->render('@gifford/encounter_report.html.twig', [
    'pid' => $pid,
    'encounter' => $encounter,
    'patient' => $reports->patient($pid, $encounter),
    'reports' => $reports->forEncounter($pid, $encounter),
]);
