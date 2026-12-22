<?php

/**
 * The text of an email asking the reading radiologist for an addendum, for a quality measure
 * the report as written can't meet (e.g. 405: an incidental renal cyst with nothing said about
 * follow-up). The coder copies it into the practice's secure email; nothing is sent from here.
 * It names the exam by accession and date of service only, not the patient.
 *
 * A prompt addendum in the normal course is part of the final report; asking for one long after
 * the read, to change the answer, is not (Stephen Waite, 2026-11-08). So a request for a read more
 * than LATE_DAYS old says so on the page.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Measure;

final readonly class AddendumRequest
{
    /** Days after the read past which an addendum is no longer the normal course. */
    public const LATE_DAYS = 30;

    public function __construct(
        public string $to,
        public string $subject,
        public string $body,
        public ?int $daysSinceRead,
    ) {
    }

    public function isLate(): bool
    {
        return $this->daysSinceRead !== null && $this->daysSinceRead > self::LATE_DAYS;
    }

    /**
     * @param string $readerEmail the reading radiologist's email on the site; '' when none
     * @param string $sender the coder's name, to sign with
     */
    public static function for(PendingMeasure $item, string $readerEmail, string $sender, \DateTimeImmutable $today): self
    {
        $reader = trim($item->reader);
        $exam = $item->code . ($item->modifiers === '' ? '' : '-' . $item->modifiers);
        $lines = [
            $reader === '' ? 'Doctor,' : 'Dr. ' . self::lastName($reader) . ',',
            '',
            sprintf('Your read of %s on %s, accession %s, has no statement we need for a quality measure:', $exam, self::usDate($item->dateOfService), $item->accession),
        ];
        foreach ($item->measures as $measure) {
            $lines[] = '- ' . self::ask($measure);
        }
        $lines[] = '';
        $lines[] = 'If it applies, could you add an addendum to the report?';
        $lines[] = '';
        $lines[] = 'Thank you,';
        $lines[] = $sender;
        $lines[] = 'Care Management Solutions, billing for Rutland Radiologists PC';

        return new self(
            $readerEmail,
            sprintf('Addendum request: accession %s, DOS %s', $item->accession, self::usDate($item->dateOfService)),
            implode("\n", $lines),
            self::daysSinceRead($item, $today),
        );
    }

    /** What the measure needs the report to say. */
    public static function ask(Measure $measure): string
    {
        return match ($measure) {
            Measure::Qmm26 => 'Screening ultrasound for abdominal aortic aneurysm: please state the finding with the follow-up recommendation and its source (or, when negative, that no further screening is needed).',
            Measure::M364 => 'Incidental pulmonary nodule: please state the follow-up recommendation (or that none is needed) per guideline, with interval, modality and the guideline named.',
            Measure::M405 => 'Incidental renal or adrenal lesion: please state whether follow-up imaging is recommended for it (and the medical reason if it is).',
            Measure::M406 => 'Incidental thyroid nodule under 1.0 cm: please state whether follow-up imaging is recommended for it (and the medical reason if it is).',
        };
    }

    /** "Reader, Ray" or "Ray Reader" -> "Reader". */
    private static function lastName(string $name): string
    {
        if (str_contains($name, ',')) {
            return trim(explode(',', $name)[0]);
        }
        $parts = preg_split('/\s+/', $name);
        $last = is_array($parts) ? end($parts) : false;

        return $last === false ? $name : $last;
    }

    private static function usDate(string $ymd): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);

        return $date === false ? $ymd : $date->format('m/d/Y');
    }

    /** From the report's signed date, else the date of service; null when neither reads. */
    private static function daysSinceRead(PendingMeasure $item, \DateTimeImmutable $today): ?int
    {
        $read = null;
        $signed = $item->report->signed ?? '';
        if (preg_match('#^(\d{1,2}/\d{1,2}/\d{4})#', $signed, $m) === 1) {
            $read = \DateTimeImmutable::createFromFormat('!m/d/Y', $m[1]) ?: null;
        }
        $read ??= \DateTimeImmutable::createFromFormat('!Y-m-d', $item->dateOfService) ?: null;
        if ($read === null) {
            return null;
        }

        return (int) $read->diff($today->setTime(0, 0))->format('%r%a');
    }
}
