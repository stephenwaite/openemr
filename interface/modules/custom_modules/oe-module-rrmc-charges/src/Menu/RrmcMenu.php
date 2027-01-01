<?php

/**
 * Adds the coding page to the Fees menu as "RRMC Charges", for users with
 * Fees > Billing access, and the payer code page as "RRMC Payer Codes", for
 * users with Admin > Practice access.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2024-2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\RrmcCharges\Menu;

use OpenEMR\Menu\MenuEvent;
use stdClass;

final class RrmcMenu
{
    private const FEES_MENU_ID = 'feeimg';
    private const CODING_URL = '/interface/modules/custom_modules/oe-module-rrmc-charges/public/index.php';
    private const PAYERS_URL = '/interface/modules/custom_modules/oe-module-rrmc-charges/public/payers.php';

    public function apply(MenuEvent $event): void
    {
        $menu = $event->getMenu();
        foreach ($menu as $item) {
            if ($item instanceof stdClass && ($item->menu_id ?? null) === self::FEES_MENU_ID) {
                $children = is_array($item->children ?? null) ? $item->children : [];
                $children[] = self::codingEntry();
                $children[] = self::payersEntry();
                $item->children = $children;
                break;
            }
        }
        $event->setMenu($menu);
    }

    private static function codingEntry(): stdClass
    {
        $entry = new stdClass();
        $entry->label = xl('RRMC Charges');
        $entry->menu_id = 'bill0';
        $entry->target = 'bill';
        $entry->url = self::CODING_URL;
        $entry->children = [];
        $entry->requirement = 0;
        $entry->acl_req = ['acct', 'bill'];
        return $entry;
    }

    /** The payer code page; for those who may edit insurance companies. */
    private static function payersEntry(): stdClass
    {
        $entry = new stdClass();
        $entry->label = xl('RRMC Payer Codes');
        $entry->menu_id = 'bill0';
        $entry->target = 'bill';
        $entry->url = self::PAYERS_URL;
        $entry->children = [];
        $entry->requirement = 0;
        $entry->acl_req = ['admin', 'practice'];
        return $entry;
    }
}
