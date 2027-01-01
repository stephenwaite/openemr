<?php

/**
 * Railroad Medicare (the Railroad Retirement Board's Part B, processed by Palmetto GBA)
 * pays the professional claims of a railroad retiree; the hospital's own claims go to the
 * Medicare contractor either way, so Gifford registers these patients as plain Medicare.
 * A person who moves a patient to Railroad Medicare after Medicare denies a claim as the
 * RRB's keeps it: while the policy on file is Railroad Medicare with the member id Gifford
 * sends (the same MBI), a visit Gifford sends as Medicare posts under Railroad Medicare and
 * the policy is left alone (Stephen Waite, 2026-12-22).
 *
 * Railroad Medicare is told by the payer ID of the insurance company, not by a mnemonic.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Post;

final readonly class RailroadMedicare
{
    /** The payer ID of Railroad Medicare (Palmetto GBA). */
    public const PAYER_ID = '00882';

    /**
     * Whether the policy on file is kept for a policy Gifford sent as Medicare.
     *
     * @param string $onFilePayerId the payer ID of the insurance company of the policy on file
     * @param string $onFileMemberId the member id of the policy on file
     * @param string $sentMemberId the member id Gifford sent
     */
    public static function keeps(string $onFilePayerId, string $onFileMemberId, string $sentMemberId): bool
    {
        $member = strtoupper(trim($sentMemberId));

        return strtoupper(trim($onFilePayerId)) === self::PAYER_ID
            && $member !== ''
            && strtoupper(trim($onFileMemberId)) === $member;
    }
}
