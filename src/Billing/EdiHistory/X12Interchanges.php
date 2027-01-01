<?php

/**
 * Splits the text of an X12 file into its interchanges, each with the separators its ISA declares
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026-2027 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\EdiHistory;

final class X12Interchanges
{
    /**
     * The ISA segment is fixed width: 106 characters, its 4th the element separator, its
     * 105th the component separator and its 106th the segment terminator.
     */
    private const ISA_LENGTH = 106;

    private function __construct()
    {
    }

    /**
     * Split a file into its interchanges, and each interchange into segments of elements,
     * using the separators that interchange's ISA declares. A file can hold more than one
     * interchange, and they need not use the same separators.
     *
     * @return list<array{segments: list<non-empty-list<string>>, component: non-empty-string}>
     *         empty when the text is not X12
     */
    public static function split(string $text): array
    {
        $interchanges = [];
        $rest = ltrim($text);
        while (strlen($rest) >= self::ISA_LENGTH && str_starts_with($rest, 'ISA')) {
            $elementSeparator = $rest[3];
            $component = $rest[self::ISA_LENGTH - 2];
            $terminator = $rest[self::ISA_LENGTH - 1];
            // Segments that end with a line break only: CR, LF or CRLF.
            if ($terminator === "\r" || $terminator === "\n") {
                $rest = str_replace(["\r\n", "\r"], "\n", $rest);
                $terminator = "\n";
            }
            if (ctype_alnum($elementSeparator) || ctype_alnum($terminator) || $elementSeparator === $terminator) {
                break;
            }

            $segments = [];
            $consumed = 0;
            foreach (explode($terminator, $rest) as $raw) {
                $consumed += strlen($raw) + 1;
                $raw = trim($raw, " \t\r\n");
                if ($raw === '') {
                    continue;
                }
                $segment = array_map(trim(...), explode($elementSeparator, $raw));
                $segments[] = $segment;
                if ($segment[0] === 'IEA') {
                    break;
                }
            }
            $interchanges[] = ['segments' => $segments, 'component' => $component];
            $rest = ltrim(substr($rest, $consumed));
        }

        return $interchanges;
    }
}
