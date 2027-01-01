<?php

/**
 * Isolated tests for the payer code page's form check and for reading the
 * unplaced payer codes out of err248.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\RrmcCharges;

require_once __DIR__ . '/autoload.php';

use Cmsvt\OpenEMR\Modules\RrmcCharges\Payer\PayerCodeForm;
use Cmsvt\OpenEMR\Modules\RrmcCharges\Payer\PayerCodeProblem;
use Cmsvt\OpenEMR\Modules\RrmcCharges\Payer\UnmappedCodes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PayerCodeFormTest extends TestCase
{
    #[Test]
    #[DataProvider('codes')]
    public function rrmcsCodeIsTakenAsTheChargeFileSendsIt(?string $expected, string $typed): void
    {
        $this->assertSame($expected, PayerCodeForm::code($typed));
    }

    /**
     * @return array<string, array{?string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function codes(): array
    {
        return [
            'five digits' => ['00010', '00010'],
            'a number typed short is zero-filled' => ['00010', '10'],
            'spaces around it' => ['00931', ' 931 '],
            'letters are uppercased, not filled' => ['AB1', 'ab1'],
            'blank' => [null, '   '],
            'six characters' => [null, '000100'],
            'punctuation' => [null, "1'; --"],
        ];
    }

    #[Test]
    public function aCodeAndACompanyFromTheListAreAccepted(): void
    {
        $form = PayerCodeForm::parse('433', '1180 MVP MEDICARE ADVANTAGE');
        $this->assertTrue($form->isValid());
        $this->assertSame('00433', $form->rrmcCode);
        $this->assertSame(1180, $form->companyId);
    }

    #[Test]
    public function aCompanyIdAloneIsAccepted(): void
    {
        $form = PayerCodeForm::parse('00010', ' 3 ');
        $this->assertTrue($form->isValid());
        $this->assertSame(3, $form->companyId);
    }

    #[Test]
    #[DataProvider('refused')]
    public function aBadFormSaysWhy(string $code, string $company, PayerCodeProblem $problem): void
    {
        $form = PayerCodeForm::parse($code, $company);
        $this->assertFalse($form->isValid());
        $this->assertSame($problem, $form->problem);
        $this->assertSame(0, $form->companyId);
    }

    /**
     * @return array<string, array{string, string, PayerCodeProblem}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refused(): array
    {
        return [
            'no code' => ['', '3 MEDICARE', PayerCodeProblem::Code],
            'a code too long' => ['1234567', '3 MEDICARE', PayerCodeProblem::Code],
            'no company' => ['00010', '', PayerCodeProblem::Company],
            'a name without its id' => ['00010', 'MEDICARE', PayerCodeProblem::Company],
            'company zero' => ['00010', '0 NOTHING', PayerCodeProblem::Company],
            'a number too long to be an id' => ['00010', '12345678901', PayerCodeProblem::Company],
        ];
    }

    #[Test]
    public function unplacedCodesAreCountedFromErr248Lines(): void
    {
        $codes = UnmappedCodes::inLines([
            'HOSP=00777 00123456 DOE;JANE BAD HOSPITAL CODE ',
            'HOSP=00777 00999999 ROE;JOHN BAD HOSPITAL CODE ',
            'HOSP=00010 00123456 DOE;JANE BAD INSURANCE CODE ',
            'HAVE TO REVINS IN GP FOR 00123456 DOE;JANE AND CHANGE INS IN AC',
            'HOSP=AB12 00555555 POE;ANN BAD HOSPITAL CODE ',
        ]);
        $this->assertSame(['00777' => 2, 'AB12' => 1], $codes);
    }

    #[Test]
    public function onlyTheNewestErr248FilesOfAFolderAreRead(): void
    {
        $folder = sys_get_temp_dir() . '/rrmc-unmapped-' . bin2hex(random_bytes(4)) . '/';
        mkdir($folder);
        try {
            for ($i = 1; $i <= 14; $i++) {
                $file = sprintf('%serr248-11-%02d-26-09-00', $folder, $i);
                file_put_contents($file, sprintf("HOSP=%05d 00123456 DOE;JANE BAD HOSPITAL CODE \n", $i));
                touch($file, 1_800_000_000 + $i);
            }
            file_put_contents($folder . 'errfile248-11-14-26-09-00', "HOSP=99999 00123456 DOE;JANE BAD HOSPITAL CODE \n");
            $codes = UnmappedCodes::inFolder($folder);
            $this->assertCount(12, $codes, 'the twelve newest err248 files, not errfile248');
            $this->assertArrayNotHasKey('00001', $codes);
            $this->assertArrayNotHasKey('00002', $codes);
            $this->assertArrayNotHasKey('99999', $codes);
            $this->assertSame(1, $codes['00014'] ?? null);
            $this->assertSame([], UnmappedCodes::inFolder($folder . 'nothing-here/'));
        } finally {
            foreach (glob($folder . '*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($folder);
        }
    }
}
