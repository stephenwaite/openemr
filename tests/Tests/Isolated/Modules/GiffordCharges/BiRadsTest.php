<?php

/**
 * Isolated tests for the BI-RADS category read from a mammogram report.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\GiffordCharges;

require_once __DIR__ . '/autoload.php';

use Cmsvt\OpenEMR\Modules\GiffordCharges\Dx\BiRads;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BiRadsTest extends TestCase
{
    /**
     * @return array<string, array{string, ?int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function reportProvider(): array
    {
        return [
            'the category after the name' => ["IMPRESSION: Incomplete.\nBI-RADS 0: additional imaging needed.", 0],
            'with the word category' => ['BI-RADS Category 2: benign.', 2],
            'no hyphen, a colon' => ['BIRADS: 1 negative', 1],
            'the registered mark and more words' => ['ACR BI-RADS(R) assessment category 4 - suspicious', 4],
            'lower case' => ['bi-rads category 3', 3],
            'the overall category closes the report' => ['Right: BI-RADS 1. Left: BI-RADS 0. Overall BI-RADS Category: 0', 0],
            'the last one stated is taken' => ['BI-RADS 0 on the screening views. Final assessment: BI-RADS 2.', 2],
            'the density is a letter' => ["Breast density: BI-RADS density category B.\nBI-RADS 1.", 1],
            'the density alone is no category' => ['Breast density: BI-RADS density category B.', null],
            'the edition is no category' => ['Reported per ACR BI-RADS 5th edition.', null],
            'a number that is no category' => ['BI-RADS 12', null],
            'none stated' => ['IMPRESSION: Benign findings.', null],
            'no report' => ['', null],
        ];
    }

    #[DataProvider('reportProvider')]
    public function testCategory(string $report, ?int $category): void
    {
        $this->assertSame($category, BiRads::category($report));
    }

    public function testCategoryZeroIsIncomplete(): void
    {
        $this->assertSame(BiRads::INCOMPLETE, BiRads::category('BI-RADS Category 0: Incomplete'));
    }
}
