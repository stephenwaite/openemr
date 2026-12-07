<?php

/**
 * Gifford Dx Lists (Fees > Gifford Dx Lists): the coders' Medicare exam lists, the
 * diagnoses that support each exam and the notes that go to the model with it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../../globals.php';

use Cmsvt\OpenEMR\Modules\GiffordCharges\Dx\DxRepository;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Dx\ExamLists;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use Twig\Loader\FilesystemLoader;

if (!AclMain::aclCheckCore('acct', 'bill')) {
    AccessDeniedHelper::denyWithTemplate('ACL check failed for acct/bill: Gifford Dx Lists', xl('Gifford Dx Lists'));
}

$clock = ServiceContainer::getClock();
$lists = new ExamLists();
$request = CurrentRequest::get();
$authUser = SessionWrapperFactory::getInstance()->getActiveSession()->get('authUserID');
$userId = is_numeric($authUser) ? (int) $authUser : 0;
$messages = [];
$entered = ['codes' => '', 'only' => '', 'note' => '', 'name' => '', 'cpts' => '', 'requires' => null, 'requires_one_of' => null];
$examId = $request->query->getInt('exam');

if ($request->isMethod('POST')) {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
    $form = $request->request;
    $examId = $form->getInt('exam');
    $errors = [];
    $done = '';
    switch ($form->getString('form_action')) {
        case 'add_exam':
            [$newId, $errors] = $lists->addExam($form->getString('name'), $form->getString('cpts'), $userId, $clock->now());
            if ($newId !== null) {
                $examId = $newId;
                $done = xl('Exam added. Add the diagnoses that support it.');
            } else {
                $entered['name'] = $form->getString('name');
                $entered['cpts'] = $form->getString('cpts');
            }
            break;
        case 'set_cpts':
            $errors = $lists->setCpts($examId, $form->getString('cpts'), $userId, $clock->now());
            $done = xl('CPT codes saved.');
            break;
        case 'add_codes':
            $codes = $form->getString('codes');
            $invalid = (new DxRepository())->invalidCodes(ExamLists::singleCodes($codes));
            [$added, $changed, $errors] = $lists->addCodes($examId, $codes, $form->getString('only_cpts'), $userId, $clock->now(), $invalid);
            $done = sprintf(xl('Added %d; changed the CPT codes of %d already on the list.'), $added, $changed);
            if ($errors !== []) {
                $entered['codes'] = $codes;
                $entered['only'] = $form->getString('only_cpts');
            }
            break;
        case 'set_rules':
            $requires = $form->getString('requires');
            $oneOf = $form->getString('requires_one_of');
            $invalid = (new DxRepository())->invalidCodes([...ExamLists::singleCodes($requires), ...ExamLists::singleCodes($oneOf)]);
            $errors = $lists->setRules($examId, $requires, $oneOf, $form->getBoolean('once_per_lifetime'), $form->getBoolean('not_enforced'), $userId, $clock->now(), $invalid);
            $done = xl('Rules saved.');
            if ($errors !== []) {
                $entered['requires'] = $requires;
                $entered['requires_one_of'] = $oneOf;
            }
            break;
        case 'remove_code':
            $lists->removeCode($examId, $form->getInt('id'));
            $done = xl('Removed.');
            break;
        case 'add_note':
            $errors = $lists->addNote($examId, $form->getString('note'), $userId, $clock->now());
            $done = xl('Note added.');
            if ($errors !== []) {
                $entered['note'] = $form->getString('note');
            }
            break;
        case 'remove_note':
            $lists->removeNote($examId, $form->getInt('id'));
            $done = xl('Note removed.');
            break;
    }
    $messages[] = $errors === [] ? ['success', $done] : ['danger', xl('Not saved') . ': ' . implode('; ', $errors)];
}

$twig = ServiceContainer::getTwig();
$loader = $twig->getLoader();
if (!$loader instanceof FilesystemLoader) {
    throw new RuntimeException('Unexpected Twig loader');
}
$loader->addPath(__DIR__ . '/../templates', 'gifford');
echo $twig->render('@gifford/dx_lists.html.twig', [
    'messages' => $messages,
    'exams' => $lists->exams(),
    'exam' => $examId > 0 ? $lists->exam($examId) : null,
    'entered' => $entered,
]);
