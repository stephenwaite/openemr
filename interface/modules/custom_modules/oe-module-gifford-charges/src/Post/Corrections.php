<?php

/**
 * Settles Gifford's reversal and addendum rows (CorrectionRow) before a posting run, so
 * that neither posts as a charge and a reversed charge never posts.
 *
 * A reversal finds the charge it undoes by original_oid, never by code (the 12-21 file
 * reversed a posted 93971 with a 93931 row):
 * - not posted yet (staged or held, from this file or an earlier one): the charge is marked
 *   reversed and the reversal done; nothing for a person;
 * - posted, and its fee sheet line already gone or deleted: the same;
 * - posted and not billed: held until a person deletes the line from the fee sheet;
 * - posted and billed: held with the payer, its claim number and how the claim is
 *   corrected (a replacement claim, or for Medicare a reopening), until the line is off the
 *   fee sheet, or a person skips it.
 * A held reversal clears itself on the run after its line is off the fee sheet (held lines
 * are read every run). It is held too when the charge was never received, was marked a
 * duplicate, or the reversal undoes fewer units than the charge has. A reversal never
 * changes the fee sheet or a claim itself (Stephen Waite, 2026-12-23).
 *
 * An addendum is matched by accession, the only link it carries. It is done when no charge
 * on the accession is billed yet (the report views show every report of the accession), and
 * held for a coder to read when one is billed, with how to correct the claim if the
 * diagnoses change. It is held while no charge on its accession has come.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Post;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Stage\LineStatus;

final readonly class Corrections
{
    /** The start of the problem a reversal is held with. */
    public const REVERSAL_PREFIX = 'reversal:';

    /** The start of the problem an addendum is held with. */
    public const ADDENDUM_PREFIX = 'addendum:';

    public function __construct(
        private ChargeLineRepository $lines = new ChargeLineRepository(),
        private PostedCharges $posted = new PostedCharges(),
    ) {
    }

    /**
     * Settle the reversal and addendum rows among $pending.
     *
     * @param list<PendingLine> $pending
     * @return array{lines: list<PendingLine>, awaiting: array<int, int>} the lines left to post,
     *     and the posted charges whose reversal waits for a person (line id => reversal line id)
     */
    public function apply(array $pending, \DateTimeImmutable $now, PostResult $result): array
    {
        /** @var array<int, true> $settled line ids that are not to post */
        $settled = [];
        /** @var array<int, int> $awaiting */
        $awaiting = [];
        foreach ($pending as $line) {
            $kind = CorrectionRow::of($line->row);
            if ($kind === null) {
                continue;
            }
            $settled[$line->id] = true;
            $problem = $kind === CorrectionRow::Reversal
                ? $this->reverse($line, $now, $result, $settled, $awaiting)
                : $this->addendum($line, $now, $result);
            if ($problem !== null) {
                $this->lines->hold($line->id, [$problem], $now);
                $result->held++;
            }
        }

        return [
            'lines' => array_values(array_filter($pending, static fn (PendingLine $line): bool => !isset($settled[$line->id]))),
            'awaiting' => $awaiting,
        ];
    }

    /**
     * @param array<int, true> $settled
     * @param array<int, int> $awaiting
     * @return ?string the problem it is held with; null when it is done
     */
    private function reverse(PendingLine $line, \DateTimeImmutable $now, PostResult $result, array &$settled, array &$awaiting): ?string
    {
        $originalId = $line->row->get('original_oid');
        if ($originalId === '') {
            return self::REVERSAL_PREFIX . ' Gifford sent no original_oid, so the charge it reverses is not known; reverse it by hand, then skip this line';
        }
        $original = $this->lines->findByUniqueId($originalId, $line->id);
        if ($original === null) {
            return self::REVERSAL_PREFIX . ' the charge it reverses has not come from Gifford; skip this line if it never will';
        }
        if (CorrectionRow::of($original['raw']) !== null) {
            return sprintf('%s its original_oid names line id %d, which is not a charge; check with Gifford, then skip this line', self::REVERSAL_PREFIX, $original['id']);
        }

        $code = $original['code'];
        $dos = $original['date_of_service'];
        $units = (int) ($original['raw']['chg_units'] ?? '0');
        $reversing = abs((int) $line->row->get('chg_units'));
        if ($reversing !== 0 && $units > 0 && $reversing !== $units) {
            return sprintf(
                '%s it reverses %d of the %d units of %s DOS %s (line id %d); change the charge by hand, then skip this line',
                self::REVERSAL_PREFIX,
                $reversing,
                $units,
                $code,
                $dos,
                $original['id']
            );
        }

        $stage = match (LineStatus::tryFrom($original['status'])) {
            LineStatus::Staged, LineStatus::Held => 'pending',
            LineStatus::Skipped, LineStatus::Reversed => 'not posted',
            LineStatus::Posted => 'posted',
            LineStatus::Duplicate, LineStatus::Reversal, LineStatus::Addendum, null => 'other',
        };
        if ($stage === 'pending') {
            $this->lines->markReversed($original['id'], $line->id, $now);
            $settled[$original['id']] = true;
            return $this->done($line, sprintf('reversed %s DOS %s (line id %d) before it posted', $code, $dos, $original['id']), $now, $result);
        }
        if ($stage === 'not posted') {
            return $this->done($line, sprintf('%s DOS %s (line id %d) was not posted (%s)', $code, $dos, $original['id'], $original['status']), $now, $result);
        }
        if ($stage === 'other') {
            return sprintf(
                '%s it reverses %s DOS %s (line id %d), marked %s; check what posted for it, then skip this line',
                self::REVERSAL_PREFIX,
                $code,
                $dos,
                $original['id'],
                $original['status']
            );
        }

        $fee = $this->posted->activeLine($original['billing_id']);
        if ($fee === null) {
            $this->lines->markReversed($original['id'], $line->id, $now);
            return $this->done($line, sprintf('reversed %s DOS %s (line id %d), already off the fee sheet', $code, $dos, $original['id']), $now, $result);
        }
        $awaiting[$original['id']] = $line->id;
        if (!$fee['billed']) {
            return sprintf(
                '%s Gifford reversed %s DOS %s, posted on encounter %d and not billed yet: delete it from the fee sheet; this line clears itself on the next run',
                self::REVERSAL_PREFIX,
                $code,
                $dos,
                $fee['encounter']
            );
        }
        $claim = $this->posted->lastClaim($fee['pid'], $fee['encounter']);

        return sprintf(
            '%s Gifford reversed %s DOS %s, billed %s to %s on encounter %d: %s. Take %s off the fee sheet when the claim is corrected and this line clears itself, or skip it once the claim is done',
            self::REVERSAL_PREFIX,
            $code,
            $dos,
            $fee['bill_date'],
            $claim['payer'],
            $fee['encounter'],
            CorrectionRow::claimRoute($claim['medicare'], $claim['claim_number']),
            $code
        );
    }

    /**
     * @return ?string the problem it is held with; null when it is done
     */
    private function addendum(PendingLine $line, \DateTimeImmutable $now, PostResult $result): ?string
    {
        $accession = $line->row->get('chg_accession');
        $charges = array_filter(
            $this->lines->onAccession($accession, $line->id),
            static fn (array $other): bool => CorrectionRow::of($other['raw']) === null
                && !in_array($other['status'], [LineStatus::Skipped->value, LineStatus::Duplicate->value, LineStatus::Reversed->value], true)
        );
        if ($charges === []) {
            return sprintf('%s no charge on accession %s has come from Gifford; this line clears itself when one comes, or skip it', self::ADDENDUM_PREFIX, $accession);
        }

        $billed = [];
        foreach ($charges as $charge) {
            if ($charge['status'] !== LineStatus::Posted->value) {
                continue;
            }
            $fee = $this->posted->activeLine($charge['billing_id']);
            if ($fee !== null && $fee['billed']) {
                $billed[] = ['charge' => $charge, 'fee' => $fee];
            }
        }
        if ($billed === []) {
            return $this->addendumDone($line, $accession, $now, $result);
        }

        $first = $billed[0];
        $claim = $this->posted->lastClaim($first['fee']['pid'], $first['fee']['encounter']);

        return sprintf(
            '%s the report changed after %s DOS %s was billed %s to %s on encounter %d: read the addendum and, if the diagnoses change, %s. Skip this line when done',
            self::ADDENDUM_PREFIX,
            implode(', ', array_map(static fn (array $b): string => $b['charge']['code'], $billed)),
            $first['charge']['date_of_service'],
            $first['fee']['bill_date'],
            $claim['payer'],
            $first['fee']['encounter'],
            CorrectionRow::claimRoute($claim['medicare'], $claim['claim_number'])
        );
    }

    private function done(PendingLine $line, string $note, \DateTimeImmutable $now, PostResult $result): null
    {
        $this->lines->markCorrectionDone($line->id, LineStatus::Reversal, $note, $now);
        $result->reversals++;

        return null;
    }

    private function addendumDone(PendingLine $line, string $accession, \DateTimeImmutable $now, PostResult $result): null
    {
        $this->lines->markCorrectionDone($line->id, LineStatus::Addendum, 'addendum to accession ' . $accession . ': nothing to post, the report is kept', $now);
        $result->addenda++;

        return null;
    }
}
