<?php

/**
 * Why SameDayMerger left a visit on its own encounter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Post;

/** Backed: the value is the text the command prints. */
enum MergeSkip: string
{
    case Gone = 'the encounter is no longer there, or not on that date';
    case Billed = 'a charge of it is billed';
    case OtherBilled = 'a charge of the day\'s other encounter is billed';
    case ClaimHistory = 'it has a claim on record';
    case Worked = 'it has a payment, adjustment, statement or billing note';
    case OtherForms = 'it has a form the import did not make';
    case Linked = 'a document, order, issue or product sale is linked to it';
    case DiffersOnClaim = 'the visits differ in place of service, payers, authorization, work comp or accident date';
    case Facility = 'the encounters differ in facility, billing facility or place of service';
    case NoReferrer = 'the file names no referring provider (NPI) for it';
    case ReferrerChanged = 'its referring provider is not the one the file names: a person changed it';
    case OrdererChanged = 'its ordering provider is not its referring provider: a person set it';
    case PaperReferrers = 'the primary payer is billed on paper and the referring providers differ';
    case BillingOptions = 'the Misc Billing Options of the two encounters differ';
    case TooManyDiagnoses = 'together they have more diagnoses than a claim takes';
}
