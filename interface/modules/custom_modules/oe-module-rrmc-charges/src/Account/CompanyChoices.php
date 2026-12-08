<?php

/**
 * Which of the site's insurance companies RRMC most likely meant, when it sends
 * one of its miscellaneous payer codes with the payer's name and address
 * written out. Step 3 lists the best few for the biller; a clear best match
 * becomes the answer's default.
 *
 * A company scores for the street number of its first address line (a PO box
 * says the most), its ZIP, and the words of RRMC's payer name in its own name.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\RrmcCharges\Account;

use Cmsvt\OpenEMR\Modules\RrmcCharges\Lookup\PayerCompany;

final class CompanyChoices
{
    /** How many companies the biller is shown. */
    public const SHOWN = 8;

    private const STREET_NUMBER = 4;
    private const ZIP = 2;
    private const WHOLE_NAME = 3;
    private const PART_OF_NAME = 1;
    /** A default needs more than a name or a ZIP alone. */
    private const CLEAR_MATCH = 5;

    /** Words in too many payers' names to tell them apart. */
    private const COMMON_WORDS = [
        'AMERICA', 'AMERICAN', 'AND', 'ASSURANCE', 'BENEFIT', 'BENEFITS', 'BOX', 'CARE', 'CO', 'COMPANY', 'CORP',
        'GROUP', 'HEALTH', 'HEALTHCARE', 'INC', 'INS', 'INSURANCE', 'LIFE', 'MEDICAL', 'MUTUAL', 'OF', 'PLAN',
        'PLANS', 'PO', 'SERVICES', 'THE',
    ];

    /**
     * @return list<string> the name's words in capitals, without the common ones
     *                      when $dropCommon (RRMC's names; not what the biller types)
     */
    public static function nameWords(string $name, bool $dropCommon): array
    {
        $words = preg_split('/[^A-Z0-9]+/', strtoupper($name), -1, PREG_SPLIT_NO_EMPTY);
        $words = is_array($words) ? $words : [];
        $kept = array_filter(
            $words,
            static fn(string $word): bool => strlen($word) > 1 && !($dropCommon && in_array($word, self::COMMON_WORDS, true))
        );
        return array_values(array_unique($kept));
    }

    /**
     * @return list<string> the street's numbers of three digits or more ("2034" of "PO BOX 2034")
     */
    public static function streetNumbers(string $street): array
    {
        preg_match_all('/\d{3,}/', $street, $matches);
        return array_values(array_unique($matches[0]));
    }

    /** The first five digits of a ZIP, or '' when it has fewer. */
    public static function zip(string $zip): string
    {
        $digits = preg_replace('/\D/', '', $zip) ?? '';
        return strlen($digits) >= 5 ? substr($digits, 0, 5) : '';
    }

    /**
     * @param list<PayerCompany> $candidates
     * @param list<string> $nameWords
     * @param list<string> $streetNumbers
     * @return list<array{PayerCompany, int}> the companies that score, best first, ties by id
     */
    public static function rank(array $candidates, array $nameWords, array $streetNumbers, string $zip): array
    {
        $ranked = [];
        foreach ($candidates as $company) {
            $score = self::score($company, $nameWords, $streetNumbers, $zip);
            if ($score > 0) {
                $ranked[] = [$company, $score];
            }
        }
        usort($ranked, static fn(array $a, array $b): int => [$b[1], $a[0]->id] <=> [$a[1], $b[0]->id]);
        return $ranked;
    }

    /**
     * The best company when it is clearly the best: its address agrees and no
     * other company scores as well.
     *
     * @param list<array{PayerCompany, int}> $ranked from rank()
     */
    public static function clearMatch(array $ranked): ?PayerCompany
    {
        if ($ranked === [] || $ranked[0][1] < self::CLEAR_MATCH) {
            return null;
        }
        if (isset($ranked[1]) && $ranked[1][1] === $ranked[0][1]) {
            return null;
        }
        return $ranked[0][0];
    }

    /**
     * @param list<string> $nameWords
     * @param list<string> $streetNumbers
     */
    private static function score(PayerCompany $company, array $nameWords, array $streetNumbers, string $zip): int
    {
        $score = 0;
        $numbers = self::streetNumbers($company->street);
        if (array_intersect($streetNumbers, $numbers) !== []) {
            $score += self::STREET_NUMBER;
        }
        if ($zip !== '' && self::zip($company->zip) === $zip) {
            $score += self::ZIP;
        }
        if ($nameWords !== []) {
            $words = self::nameWords($company->name, false);
            $found = count(array_intersect($nameWords, $words));
            if ($found === count($nameWords)) {
                $score += self::WHOLE_NAME;
            } elseif ($found > 0) {
                $score += self::PART_OF_NAME;
            }
        }
        return $score;
    }
}
