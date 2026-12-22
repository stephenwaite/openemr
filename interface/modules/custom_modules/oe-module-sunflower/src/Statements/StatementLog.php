<?php

/**
 * Records every statement sent in patient_statements (see table.sql): one row
 * per statement and encounter, as Sunflower's server has since 2026-05.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\Sunflower\Statements;

use OpenEMR\Billing\Statement\StatementDelivery;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Events\Billing\PatientStatementSentEvent;

final readonly class StatementLog
{
    public function record(PatientStatementSentEvent $event): void
    {
        $method = match ($event->delivery) {
            StatementDelivery::Email => 'email',
            StatementDelivery::Portal => 'portal',
            StatementDelivery::Print, StatementDelivery::Download, StatementDelivery::Pdf => 'mail',
        };
        foreach ($event->encounters as $i => $encounter) {
            QueryUtils::sqlInsert(
                "INSERT INTO patient_statements " .
                "(pid, encounter, statement_date, method, amount, document_id, created_by) " .
                "VALUES (?, ?, ?, ?, ?, ?, ?)",
                [
                    $event->pid,
                    $encounter,
                    $event->statementDate,
                    $method,
                    // The amount due is the statement's, so it goes on its first row only:
                    // summing a statement's rows gives what it asked for.
                    $i === 0 ? $event->amountDue : 0.0,
                    $event->documentId,
                    $event->userId,
                ]
            );
        }
    }
}
