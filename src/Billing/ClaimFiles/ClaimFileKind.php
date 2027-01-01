<?php

/**
 * The X12 transaction sets that carry a claim, out or back
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026-2027 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\ClaimFiles;

enum ClaimFileKind
{
    case Claim;
    case Remittance;
    case Status;

    /**
     * @param string $transactionSet ST01
     */
    public static function fromTransactionSet(string $transactionSet): ?self
    {
        return match ($transactionSet) {
            '837' => self::Claim,
            '835' => self::Remittance,
            '277' => self::Status,
            default => null,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Claim => '837 claim files',
            self::Remittance => '835 remittances',
            self::Status => '277 claim status files',
        };
    }
}
