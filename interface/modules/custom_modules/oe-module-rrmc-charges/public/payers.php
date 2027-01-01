<?php

/**
 * The RRMC payer code page: which insurance company each of RRMC's payer
 * codes stands for. Step 3 gives a patient the company of the code the charge
 * file carries; a code with no row is listed in err248 as a bad hospital code.
 * Needs Admin > Practice access, like the insurance companies themselves.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../../globals.php';

use Cmsvt\OpenEMR\Modules\RrmcCharges\Globals\RrmcSettings;
use Cmsvt\OpenEMR\Modules\RrmcCharges\Payer\PayerCodeForm;
use Cmsvt\OpenEMR\Modules\RrmcCharges\Payer\PayerCodeProblem;
use Cmsvt\OpenEMR\Modules\RrmcCharges\Payer\PayerCodes;
use Cmsvt\OpenEMR\Modules\RrmcCharges\Payer\UnmappedCodes;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Core\OEGlobalsBag;
use Twig\Loader\FilesystemLoader;

if (!AclMain::aclCheckCore('admin', 'practice')) {
    AccessDeniedHelper::denyWithTemplate('ACL check failed for admin/practice: RRMC Payer Codes', xl('RRMC Payer Codes'));
}

$request = CurrentRequest::get();
$payers = new PayerCodes();
$message = '';
$error = '';
$typedCode = '';
$typedCompany = '';

if ($request->isMethod('POST')) {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
    if ($request->request->getString('action') === 'remove') {
        $code = PayerCodeForm::code($request->request->getString('rrmc_code'));
        if ($code === null) {
            $error = xl('The RRMC payer code must be 1 to 5 letters or digits');
        } else {
            $payers->remove($code);
            $message = xl('Removed') . ' ' . $code;
        }
    } else {
        $typedCode = $request->request->getString('rrmc_code');
        $typedCompany = $request->request->getString('company');
        $form = PayerCodeForm::parse($typedCode, $typedCompany);
        $error = match ($form->problem) {
            PayerCodeProblem::Code => xl('The RRMC payer code must be 1 to 5 letters or digits'),
            PayerCodeProblem::Company => xl('Choose an insurance company'),
            PayerCodeProblem::None => $payers->companyExists($form->companyId) ? '' : xl('There is no insurance company with that id'),
        };
        if ($error === '') {
            $payers->save($form->rrmcCode, $form->companyId);
            $message = xl('Saved') . ' ' . $form->rrmcCode;
            $typedCode = '';
            $typedCompany = '';
        }
    }
}

$settings = new RrmcSettings(OEGlobalsBag::getInstance(), ServiceContainer::getCrypto());

$twig = ServiceContainer::getTwig();
$loader = $twig->getLoader();
if (!$loader instanceof FilesystemLoader) {
    throw new RuntimeException('Unexpected Twig loader');
}
$loader->addPath(__DIR__ . '/../templates', 'rrmc');
echo $twig->render('@rrmc/payers.html.twig', [
    'codes' => $payers->all(),
    'companies' => $payers->companies(),
    'unmapped' => $payers->stillUnmapped(UnmappedCodes::inFolder($settings->errorFileDirectory())),
    'message' => $message,
    'error' => $error,
    'typedCode' => $typedCode,
    'typedCompany' => $typedCompany,
]);
