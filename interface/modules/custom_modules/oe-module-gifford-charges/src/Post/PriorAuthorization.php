<?php

/**
 * The prior authorization number Gifford sends with a visit (enc_auth_num), as it goes on
 * the encounter's Misc Billing Options form, from where the 837P sends it as REF*G1.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Post;

final readonly class PriorAuthorization
{
    /** What the form's Prior Auth Number holds (form_misc_billing_options.prior_auth_number). */
    public const MAX_LENGTH = 20;

    /**
     * The number for the form: the file's value without the spaces around it, or '' when
     * the file sent none, Act 111 in place of one, or one too long for the form. A cut-off
     * number would be a wrong one on the claim, so a long one is left for a person.
     */
    public static function forForm(string $sent): string
    {
        $number = trim($sent);

        return self::isAct111($number) || mb_strlen($number) > self::MAX_LENGTH ? '' : $number;
    }

    /**
     * Whether the file has "ACT111" where the number goes: Gifford's note that Vermont's
     * Act 111 asks for no prior approval of the exam. It is not a number and must not go
     * on a claim as one.
     */
    public static function isAct111(string $sent): bool
    {
        return preg_match('/^\W*ACT\W*111(?!\d)/i', $sent) === 1;
    }
}
