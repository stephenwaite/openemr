<?php

/**
 * The payer code page's form, checked: RRMC's payer code and an insurance
 * company id.
 *
 * RRMC's codes are five characters, digits with leading zeros ("00010"). A
 * number typed short is zero-filled so it is the code the charge file sends;
 * anything else is taken as typed, uppercased.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\RrmcCharges\Payer;

final readonly class PayerCodeForm
{
    public const CODE_LENGTH = 5;

    private function __construct(
        public string $rrmcCode,
        public int $companyId,
        public PayerCodeProblem $problem,
    ) {
    }

    public static function parse(string $rrmcCode, string $company): self
    {
        $code = self::code($rrmcCode);
        if ($code === null) {
            return new self('', 0, PayerCodeProblem::Code);
        }
        // The company box is a list of "id name": the id is its first word.
        $id = strtok(trim($company), " \t");
        if ($id === false || !ctype_digit($id) || (int) $id < 1 || strlen($id) > 9) {
            return new self($code, 0, PayerCodeProblem::Company);
        }
        return new self($code, (int) $id, PayerCodeProblem::None);
    }

    /** RRMC's code as the charge file sends it; null when it cannot be one. */
    public static function code(string $typed): ?string
    {
        $code = strtoupper(trim($typed));
        if ($code === '' || strlen($code) > self::CODE_LENGTH || !ctype_alnum($code)) {
            return null;
        }
        return ctype_digit($code) ? str_pad($code, self::CODE_LENGTH, '0', STR_PAD_LEFT) : $code;
    }

    public function isValid(): bool
    {
        return $this->problem === PayerCodeProblem::None;
    }
}
