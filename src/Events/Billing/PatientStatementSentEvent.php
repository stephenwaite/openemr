<?php

/**
 * A patient statement went out: printed or downloaded, emailed, or sent to the
 * patient portal, and its invoices were counted as statemented. Not dispatched
 * for a run "Without Update", which only previews.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Billing;

use OpenEMR\Billing\Statement\StatementDelivery;
use Symfony\Contracts\EventDispatcher\Event;

final class PatientStatementSentEvent extends Event
{
    public const EVENT_NAME = 'billing.patient_statement.sent';

    /**
     * @param list<int> $encounters the encounter numbers of the invoices the statement covers
     * @param string $statementDate Y-m-d
     * @param ?int $documentId the copy saved in the patient's documents; null for the portal
     * @param int $userId the user who ran the statements
     */
    public function __construct(
        public readonly int $pid,
        public readonly array $encounters,
        public readonly StatementDelivery $delivery,
        public readonly string $statementDate,
        public readonly float $amountDue,
        public readonly ?int $documentId,
        public readonly int $userId,
    ) {
    }
}
