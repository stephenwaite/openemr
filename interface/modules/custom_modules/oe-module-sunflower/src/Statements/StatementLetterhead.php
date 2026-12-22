<?php

/**
 * Prints Sunflower's text statements over the practice letterhead when the
 * "Statements: Print on Letterhead" setting is on. The letterhead is the PNG
 * named in the Statement Logo global, in the site's images folder.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\Sunflower\Statements;

use Cmsvt\OpenEMR\Modules\Sunflower\Globals\SunflowerGlobals;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Billing\TextStatementPdfEvent;

final readonly class StatementLetterhead
{
    public function __construct(private OEGlobalsBag $globals)
    {
    }

    public function apply(TextStatementPdfEvent $event): void
    {
        if (!$this->globals->getBoolean(SunflowerGlobals::STATEMENT_LETTERHEAD)) {
            return;
        }
        $event->setPdf((new LetterheadStatementPdf($this->letterheadPng()))->render($event->batch));
    }

    private function letterheadPng(): string
    {
        $logo = basename($this->globals->getString('statement_logo'));
        return $logo === '' ? '' : $this->globals->getString('OE_SITE_DIR') . '/images/' . $logo;
    }
}
