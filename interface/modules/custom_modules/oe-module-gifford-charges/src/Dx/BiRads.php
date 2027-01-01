<?php

/**
 * The BI-RADS assessment category a mammogram report states.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Dx;

/**
 * A screening mammogram read as category 0 is incomplete: the imaging that follows it is
 * the call back (DxRule::byExam()).
 */
final class BiRads
{
    /** Incomplete: additional imaging needed. */
    public const INCOMPLETE = 0;

    /**
     * "BI-RADS 0", "BIRADS Category: 2", "BI-RADS(R) assessment category 1": the name, up to
     * three of the words reports put between it and the number, then the category. Not the
     * edition ("BI-RADS 5th edition") and not the breast density, which is a letter.
     */
    private const PATTERN = '/BI-?RADS\b[^A-Z0-9]{0,6}(?:\(R\)[^A-Z0-9]{0,3})?'
        . '(?:(?:FINAL|OVERALL|ASSESSMENT|CATEGORY|CAT|CODE|SCORE|CLASSIFICATION)[^A-Z0-9]{0,4}){0,3}'
        . '([0-6])(?![0-9]|\s*(?:TH|ST|ND|RD)\b)/i';

    /**
     * The last category the report states (the assessment closes the report; one that gives
     * each breast its own ends with the overall one); null when it states none.
     */
    public static function category(string $report): ?int
    {
        if (preg_match_all(self::PATTERN, $report, $found) < 1) {
            return null;
        }

        $last = end($found[1]);

        return is_numeric($last) ? (int) $last : null;
    }
}
