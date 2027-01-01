<?php

/**
 * A charge file on RRMC's server: its name, the day in the name, when RRMC
 * wrote it (null when the server doesn't say) and whether we have a copy.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\RrmcCharges\ChargeFile;

final readonly class RemoteChargeFile
{
    public function __construct(
        public string $name,
        public \DateTimeImmutable $day,
        public ?\DateTimeImmutable $written,
        public bool $fetched,
    ) {
    }
}
