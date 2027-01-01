<?php

/**
 * Picks one claim's segments out of the text of an 837, 835 or 277 file
 *
 * Only the segments listed here are returned. Patient and subscriber names, addresses, birth
 * dates, member ids and diagnosis codes are left out, so the result can be shown to
 * someone helping with the claim.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026-2027 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\ClaimFiles;

use OpenEMR\Billing\EdiHistory\X12Interchanges;

final class ClaimExcerptReader
{
    /** Billing and pay-to provider, sent once ahead of the claims they apply to. */
    private const BILLING_ENTITIES = ['85', '87'];

    /**
     * Entities named inside an 837 claim that are not the patient or subscriber: rendering,
     * facility, referring, ordering, supervising, attending, operating and other payer.
     */
    private const CLAIM_ENTITIES = ['82', '77', 'DN', 'DK', 'DQ', '71', '72', 'PR'];

    private const CLAIM_SEGMENTS = ['LX', 'SV1', 'SV2', 'PRV', 'LIN', 'CTP', 'OI', 'CAS', 'SVD', 'AMT'];

    /** Service, adjudication, statement and admission dates. */
    private const CLAIM_DATES = ['472', '573', '434', '435'];

    /** Payer's number of the original claim, prior authorization, line item control number. */
    private const CLAIM_REFERENCES = ['F8', 'G1', '6R'];

    private const REMITTANCE_SEGMENTS = ['CAS', 'MOA', 'MIA', 'SVC', 'LQ', 'AMT'];

    /** Service (one day, or first and last), received and coverage expiration dates. */
    private const REMITTANCE_DATES = ['472', '150', '151', '050', '036'];

    private const STATUS_SEGMENTS = ['STC', 'SVC', 'QTY', 'AMT'];

    /** Payer's claim number, clearinghouse's claim number, line item control number. */
    private const STATUS_REFERENCES = ['1K', 'D9', 'FJ'];

    private const STATUS_DATES = ['472', '050'];

    private function __construct()
    {
    }

    /**
     * @param string $text the whole content of a file
     * @return list<ClaimExcerpt> one per time the claim appears, in file order; empty when
     *                            the text is not X12 or the claim is not in it
     */
    public static function read(string $text, ClaimId $claimId): array
    {
        $excerpts = [];
        foreach (X12Interchanges::split($text) as $interchange) {
            $kind = null;
            $transaction = [];
            foreach ($interchange['segments'] as $segment) {
                if ($segment[0] === 'ST') {
                    $kind = ClaimFileKind::fromTransactionSet($segment[1] ?? '');
                    $transaction = [];
                    continue;
                }
                if ($segment[0] !== 'SE') {
                    $transaction[] = $segment;
                    continue;
                }
                if ($kind !== null) {
                    foreach (self::claims($kind, $transaction, $claimId) as $segments) {
                        $excerpts[] = new ClaimExcerpt($kind, $segments);
                    }
                }
                $kind = null;
            }
        }
        return $excerpts;
    }

    /**
     * @param list<non-empty-list<string>> $transaction the segments between ST and SE
     * @return list<list<string>>
     */
    private static function claims(ClaimFileKind $kind, array $transaction, ClaimId $claimId): array
    {
        return match ($kind) {
            ClaimFileKind::Claim => self::fromClaims($transaction, $claimId),
            ClaimFileKind::Remittance => self::fromRemittance($transaction, $claimId),
            ClaimFileKind::Status => self::fromStatus($transaction, $claimId),
        };
    }

    /**
     * @param list<non-empty-list<string>> $transaction
     * @return list<list<string>>
     */
    private static function fromClaims(array $transaction, ClaimId $claimId): array
    {
        $claims = [];
        $provider = [];
        $subscriber = [];
        $entity = '';
        /** @var ?list<string> $claim null outside the claim asked for */
        $claim = null;
        $beforeClaim = true;

        foreach ($transaction as $segment) {
            $id = $segment[0];
            $qualifier = $segment[1] ?? '';
            if ($id === 'HL' || $id === 'CLM') {
                if ($claim !== null) {
                    $claims[] = $claim;
                    $claim = null;
                }
                $entity = '';
                $beforeClaim = $id === 'HL';
                $level = $segment[3] ?? '';
                if ($beforeClaim && $level === '20') {
                    $provider = [];
                }
                // A dependent's level (23) keeps the subscriber and payer above it.
                if ($beforeClaim && $level !== '23') {
                    $subscriber = [];
                }
                if ($id === 'CLM' && $claimId->matches($qualifier)) {
                    $claim = [...$provider, ...$subscriber, self::text($segment)];
                }
                continue;
            }
            if ($id === 'NM1') {
                $entity = $qualifier;
            }
            if ($beforeClaim) {
                $isBilling = in_array($entity, self::BILLING_ENTITIES, true);
                if ($isBilling && (in_array($id, ['NM1', 'N3', 'N4'], true) || ($id === 'REF' && $qualifier === 'EI'))) {
                    $provider[] = self::text($segment);
                } elseif ($id === 'SBR') {
                    $subscriber[] = self::subscriber($segment);
                } elseif ($id === 'NM1' && $entity === 'PR') {
                    $subscriber[] = self::text($segment);
                }
                continue;
            }
            if ($claim === null) {
                continue;
            }
            if ($id === 'SBR') {
                $claim[] = self::subscriber($segment);
            } elseif (
                in_array($id, self::CLAIM_SEGMENTS, true)
                || ($id === 'NM1' && in_array($qualifier, self::CLAIM_ENTITIES, true))
                || ($id === 'DTP' && in_array($qualifier, self::CLAIM_DATES, true))
                || ($id === 'REF' && in_array($qualifier, self::CLAIM_REFERENCES, true))
            ) {
                $claim[] = self::text($segment);
            }
        }
        if ($claim !== null) {
            $claims[] = $claim;
        }
        return $claims;
    }

    /**
     * @param list<non-empty-list<string>> $transaction
     * @return list<list<string>>
     */
    private static function fromRemittance(array $transaction, ClaimId $claimId): array
    {
        $claims = [];
        $check = [];
        /** @var ?list<string> $claim */
        $claim = null;

        foreach ($transaction as $segment) {
            $id = $segment[0];
            $qualifier = $segment[1] ?? '';
            if (in_array($id, ['CLP', 'LX', 'PLB'], true)) {
                if ($claim !== null) {
                    $claims[] = $claim;
                }
                $claim = $id === 'CLP' && $claimId->matches($qualifier) ? [...$check, self::text($segment)] : null;
                continue;
            }
            if ($id === 'TRN' || ($id === 'N1' && $qualifier === 'PR')) {
                $check[] = self::text($segment);
                continue;
            }
            if ($claim === null) {
                continue;
            }
            if (
                in_array($id, self::REMITTANCE_SEGMENTS, true)
                // The payer the claim was crossed over to.
                || ($id === 'NM1' && $qualifier === 'TT')
                || ($id === 'DTM' && in_array($qualifier, self::REMITTANCE_DATES, true))
                || ($id === 'REF' && $qualifier === '6R')
            ) {
                $claim[] = self::text($segment);
            }
        }
        if ($claim !== null) {
            $claims[] = $claim;
        }
        return $claims;
    }

    /**
     * @param list<non-empty-list<string>> $transaction
     * @return list<list<string>>
     */
    private static function fromStatus(array $transaction, ClaimId $claimId): array
    {
        $claims = [];
        $source = [];
        $level = '';
        /** @var ?list<string> $claim */
        $claim = null;

        foreach ($transaction as $segment) {
            $id = $segment[0];
            $qualifier = $segment[1] ?? '';
            if ($id === 'HL' || $id === 'TRN') {
                if ($claim !== null) {
                    $claims[] = $claim;
                    $claim = null;
                }
                if ($id === 'HL') {
                    $level = $segment[3] ?? '';
                    $source = $level === '20' ? [] : $source;
                } elseif ($claimId->matches($segment[2] ?? '')) {
                    $claim = [...$source, self::text($segment)];
                }
                continue;
            }
            if ($level === '20' && $id === 'NM1') {
                $source[] = self::text($segment);
                continue;
            }
            if ($claim === null) {
                continue;
            }
            if (
                in_array($id, self::STATUS_SEGMENTS, true)
                || ($id === 'REF' && in_array($qualifier, self::STATUS_REFERENCES, true))
                || ($id === 'DTP' && in_array($qualifier, self::STATUS_DATES, true))
            ) {
                $claim[] = self::text($segment);
            }
        }
        if ($claim !== null) {
            $claims[] = $claim;
        }
        return $claims;
    }

    /**
     * SBR without its group number and group name.
     *
     * @param non-empty-list<string> $segment
     */
    private static function subscriber(array $segment): string
    {
        $shown = [];
        foreach ($segment as $position => $element) {
            $shown[] = in_array($position, [3, 4], true) ? '' : $element;
        }
        return self::text($shown);
    }

    /**
     * @param list<string> $segment
     */
    private static function text(array $segment): string
    {
        return implode('*', $segment);
    }
}
