<?php

/**
 * Shows the radiology reports of a visit posted from a Gifford charge file at the top of
 * its encounter page, when the file sent a report with its charges: each accession with
 * its report folded under it, and a button to the page that prints them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Review;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Encounter\EncounterFormsListRenderEvent;

final readonly class EncounterReportLink
{
    public function __construct(private EncounterReports $reports, private OEGlobalsBag $globals)
    {
    }

    public function render(EncounterFormsListRenderEvent $event): void
    {
        $pid = $event->getPid();
        $encounter = $event->getEncounter();
        if ($pid === null || $encounter === null || $event->getAttendantType() !== 'pid') {
            return;
        }
        // The report page asks for the same access.
        if (!AclMain::aclCheckCore('acct', 'bill')) {
            return;
        }
        echo $this->html($pid, $encounter);
    }

    /**
     * The block's HTML, or '' for an encounter with no Gifford report.
     */
    public function html(int $pid, int $encounter): string
    {
        $reports = $this->reports->forEncounter($pid, $encounter);
        if ($reports === []) {
            return '';
        }
        $url = $this->globals->getString('webroot') . GiffordMenu::REPORT_URL
            . '?pid=' . attr_url((string) $pid) . '&encounter=' . attr_url((string) $encounter);

        return '<div class="gifford-encounter-report mt-2 mb-2">'
            . implode('', array_map(self::accession(...), $reports))
            . '<a class="btn btn-secondary btn-sm mt-1" href="' . attr($url) . '" target="_blank" rel="noopener"'
            . ' onclick="top.restoreSession()">' . xlt('Print Radiology Report') . '</a></div>';
    }

    /**
     * One accession: its number, codes, radiologist and referring provider always in
     * view, its report folded. The encounter names one provider and one referring
     * provider; an encounter shared by two visits of a day has an exam of each.
     */
    private static function accession(EncounterReport $accession): string
    {
        $html = '<details class="mb-1"><summary>' . xlt('Radiology Report') . ': ' . xlt('Accession') . ' '
            . text($accession->accession);
        if ($accession->codes !== []) {
            $html .= ' (' . text(implode(', ', $accession->codes)) . ')';
        }
        if ($accession->radiologist !== '') {
            $html .= '; ' . xlt('Radiologist') . ': ' . text($accession->radiologist);
        }
        if ($accession->referrer !== '') {
            $html .= '; ' . xlt('Referring Provider') . ': ' . text($accession->referrer);
        }
        $html .= '</summary>';
        foreach ($accession->reports as $report) {
            $about = array_filter([
                $report->status,
                $report->signed === '' ? '' : xl('Signed on') . ' ' . $report->signed,
                trim($accession->radiologist . ($accession->radiologistNpi === '' ? '' : ' (' . xl('NPI') . ' ' . $accession->radiologistNpi . ')')),
            ], static fn (string $part): bool => $part !== '');
            $html .= '<div class="small text-muted">' . text(implode('; ', $about)) . '</div>'
                . '<pre class="small border rounded p-2" style="white-space: pre-wrap; max-width: 70em;">'
                . text($report->text) . '</pre>';
        }

        return $html . '</details>';
    }
}
