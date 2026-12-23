<?php

/**
 * A held charge line as the review page lists it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Review;

final readonly class HeldLine
{
    /**
     * @param list<string> $problems
     * @param bool $correction held as a corrected re-send, which a person can release
     * @param bool $repeat held as a possible repeat procedure, which a person can post with 76 or 77
     * @param bool $released released, waiting for the next posting run
     * @param string $addedModifier the modifier it was released with (76 or 77), or ''
     * @param ?ReportView $report the line's report, when the file sent one
     * @param bool $expectedDenial held for Gifford's GZ modifier, which a person can release to post with GZ
     * @param bool $cci held by an NCCI edit, which a person can release to post anyway
     * @param bool $referrer held for want of a referring provider, which a person can release to post without one
     * @param bool $onHold its code is on the Hold These Codes setting: no person can release it, only skip it
     * @param bool $accident held as an accident claim missing its date or state, which a person can release and complete on the encounter
     * @param list<array{rank: int, mnemonic: string, name: string}> $genericPayers the line's policies under a generic
     *        payer that still need a person to choose the patient's insurance company
     * @param bool $priorApproval held for want of BCBSVT's authorization number, which a person can release to post without one
     * @param bool $cciPair held as the column 2 code of an NCCI pair that allows a modifier, which a person can release to post with 59
     * @param bool $lifetime held as a second exam Medicare pays once per patient, which a person can release to post anyway
     * @param bool $supplementFirst held for a Medicare supplement sent as the primary, which a person can release to post with Medicare first
     * @param bool $smokingStatus held as a lung screening CT without a clear smoking status, which a person can release to post anyway
     */
    public function __construct(
        public int $id,
        public string $fileName,
        public int $lineNumber,
        public string $receivedAt,
        public string $visitNumber,
        public string $mrn,
        public string $patientName,
        public string $accession,
        public string $dateOfService,
        public string $code,
        public array $problems,
        public bool $correction,
        public bool $repeat,
        public bool $released,
        public string $addedModifier,
        public ?ReportView $report = null,
        public bool $expectedDenial = false,
        public bool $cci = false,
        public bool $referrer = false,
        public bool $onHold = false,
        public bool $accident = false,
        public array $genericPayers = [],
        public bool $priorApproval = false,
        public bool $cciPair = false,
        public bool $lifetime = false,
        public bool $supplementFirst = false,
        public ?GiffordDetails $details = null,
        public bool $smokingStatus = false,
    ) {
    }
}
