<?php

/**
 * Lets a listener lay out a batch of fixed-width text statements as a PDF,
 * for example over the practice's letterhead. With no listener, or when none
 * supplies a PDF, the batch is printed in Courier on plain letter pages.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Billing;

use Symfony\Contracts\EventDispatcher\Event;

final class TextStatementPdfEvent extends Event
{
    public const EVENT_NAME = 'billing.statement.text_pdf';

    private ?string $pdf = null;

    /**
     * @param string $batch the statements' text; a form feed starts a page
     */
    public function __construct(public readonly string $batch)
    {
    }

    public function setPdf(string $pdf): void
    {
        $this->pdf = $pdf;
    }

    public function getPdf(): ?string
    {
        return $this->pdf;
    }
}
