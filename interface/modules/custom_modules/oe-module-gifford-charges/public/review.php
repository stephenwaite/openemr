<?php

/**
 * Gifford charge review (Fees > Gifford Charges): map new payer mnemonics, and skip or
 * release held lines.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../../globals.php';

use Cmsvt\OpenEMR\Modules\GiffordCharges\Globals\GiffordGlobals;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Parse\ChargeRowParser;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Payer\NewPayer;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Payer\PayerChange;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Payer\PayerChangeKind;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Payer\PayerImporter;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Payer\PayerMap;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\ChargePoster;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\PostSettings;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Review\ReviewRepository;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\InsuranceCompanyService;
use Twig\Loader\FilesystemLoader;

if (!AclMain::aclCheckCore('acct', 'bill')) {
    AccessDeniedHelper::denyWithTemplate('ACL check failed for acct/bill: Gifford Charges', xl('Gifford Charges'));
}

$globals = OEGlobalsBag::getInstance();
$clock = ServiceContainer::getClock();
$parser = new ChargeRowParser();
$payers = new PayerMap();
$review = new ReviewRepository($parser, $payers);
$settings = PostSettings::load($globals->getInt(GiffordGlobals::FACILITY_ID), $globals->getInt(GiffordGlobals::BILLING_FACILITY_ID));

$request = CurrentRequest::get();
$messages = [];
if ($request->isMethod('POST')) {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
    $form = $request->request;
    $mnemonic = strtoupper(trim($form->getString('mnemonic')));
    $lineId = $form->getInt('line_id');
    $now = $clock->now();

    switch ($form->getString('form_action')) {
        case 'map':
            $companyId = $form->getInt('insurance_company_id');
            if ($mnemonic === '' || !$review->companyExists($companyId)) {
                $messages[] = ['danger', xl('Choose an insurance company for the payer.')];
                break;
            }
            $payers->set($mnemonic, $companyId, $now);
            $messages[] = ['success', sprintf(xl('%s mapped. Its held lines post on the next run.'), $mnemonic)];
            break;
        case 'paper':
            $partnerId = $form->getInt('x12_partner_id');
            if ($partnerId > 0 && QueryUtils::fetchSingleValue('SELECT `id` FROM `x12_partners` WHERE `id` = ?', 'id', [$partnerId]) === null) {
                $messages[] = ['danger', xl('Choose an X12 partner from the list.')];
                break;
            }
            $payer = NewPayer::fromForm(
                $mnemonic,
                $form->getString('gifford_name'),
                $form->getInt('ins_type_code'),
                $form->getString('street'),
                $form->getString('city'),
                $form->getString('state'),
                $form->getString('zip'),
                $form->getString('payer_id'),
                $partnerId,
            );
            if ($payer->missing() !== []) {
                $messages[] = ['danger', xl('A new payer needs') . ' ' . implode(', ', $payer->missing()) . '.'];
                break;
            }
            (new PayerImporter(new InsuranceCompanyService(), $clock, $payers))->apply([
                new PayerChange(PayerChangeKind::Create, $payer->mapping(), null),
            ]);
            $messages[] = ['success', sprintf(xl('%s created and mapped. Its held lines post on the next run.'), $mnemonic)];
            break;
        case 'choose_payer':
            $authUser = SessionWrapperFactory::getInstance()->getActiveSession()->get('authUserID');
            $errors = $review->choosePayer($lineId, $form->getInt('rank'), $form->getInt('insurance_company_id'), is_numeric($authUser) ? (int) $authUser : 0, $now);
            $messages[] = $errors === []
                ? ['success', xl('Insurance chosen. The visit posts with it on the next run, and so do the patient\'s later visits with that policy.')]
                : ['danger', xl('Not saved') . ': ' . implode('; ', $errors)];
            break;
        case 'skip':
            $messages[] = $review->skip($lineId, $now)
                ? ['success', xl('Line skipped; it will not be posted.')]
                : ['warning', xl('That line is no longer held.')];
            break;
        case 'unskip':
            $messages[] = $review->unskip($lineId, $now)
                ? ['success', xl('Skip undone; the line is held again.')]
                : ['warning', xl('That line is no longer skipped.')];
            break;
        case 'release':
            $modifier = $form->getString('add_modifier');
            if ($modifier !== '' && !in_array($modifier, ReviewRepository::REPEAT_MODIFIERS, true)) {
                $messages[] = ['danger', xl('A repeat procedure is posted with modifier 76 or 77.')];
                break;
            }
            $messages[] = $review->release($lineId, $now, $modifier)
                ? ['success', $modifier === ''
                    ? xl('Line released; it posts on the next run.')
                    : sprintf(xl('Line released with modifier %s; it posts on the next run.'), $modifier)]
                : ['warning', xl('That line is no longer held.')];
            break;
        case 'change_code':
            $errors = $review->changeCode($form->getString('accession'), $form->getString('from_code'), $form->getString('new_code'), $now);
            $messages[] = $errors === []
                ? ['success', xl('Charge code changed; the charge posts with the new code.')]
                : ['danger', xl('Not changed') . ': ' . implode('; ', $errors)];
            break;
        case 'post':
            if ($settings === null) {
                $messages[] = ['danger', xl('Set the Facility ID and Billing Facility ID in Admin > Config > Gifford Charge Import first.')];
                break;
            }
            $poster = ChargePoster::forSite($clock, $globals->getBoolean(GiffordGlobals::CONFIRM_DX), $globals->getString(GiffordGlobals::HOLD_CODES));
            $result = $poster->run($settings);
            $messages[] = ['success', sprintf(xl('Posted %d lines; %d held; %d duplicates.'), $result->posted, $result->held, $result->duplicates)];
            break;
    }
}

$insuranceTypes = [];
foreach (QueryUtils::fetchRecords('SELECT `id`, `type` FROM `insurance_type_codes` ORDER BY `id`') as $row) {
    if (is_numeric($row['id'] ?? null) && is_string($row['type'] ?? null)) {
        $insuranceTypes[] = ['id' => (int) $row['id'], 'label' => $row['type']];
    }
}

$partners = [];
foreach (QueryUtils::fetchRecords('SELECT `id`, `name` FROM `x12_partners` ORDER BY `name`, `id`') as $row) {
    if (is_numeric($row['id'] ?? null) && is_string($row['name'] ?? null)) {
        $partners[] = ['id' => (int) $row['id'], 'label' => $row['name']];
    }
}

$twig = ServiceContainer::getTwig();
$loader = $twig->getLoader();
if (!$loader instanceof FilesystemLoader) {
    throw new RuntimeException('Unexpected Twig loader');
}
$loader->addPath(__DIR__ . '/../templates', 'gifford');
echo $twig->render('@gifford/review.html.twig', [
    'messages' => $messages,
    'postingOn' => $settings !== null,
    'unmappedPayers' => $review->unmappedPayers(),
    'companies' => $review->insuranceCompanies(),
    'insuranceTypes' => $insuranceTypes,
    'partners' => $partners,
    'heldLines' => $review->heldLines(),
    'skippedLines' => $review->skippedLines($clock->now()->modify('-60 days')),
]);
