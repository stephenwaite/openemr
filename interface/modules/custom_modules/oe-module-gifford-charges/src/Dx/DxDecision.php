<?php

/**
 * What DxRule decided for an accession: the codes that post, or why a coder confirms.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Dx;

final readonly class DxDecision
{
    /**
     * @param list<string> $codes the codes that post, in claim order; [] when a coder confirms
     * @param list<string> $reasons why a coder confirms; [] when the codes post
     * @param string $exam which exam rule gave the codes (a DxRule source constant) when the
     *        source is DxSource::Exam; '' otherwise
     */
    private function __construct(public DxSource $source, public array $codes, public array $reasons, public string $exam = '')
    {
    }

    /**
     * @param non-empty-list<string> $codes
     */
    public static function suggestion(array $codes): self
    {
        return new self(DxSource::Suggestion, $codes, []);
    }

    /**
     * @param non-empty-list<string> $codes
     */
    public static function gifford(array $codes): self
    {
        return new self(DxSource::Gifford, $codes, []);
    }

    /**
     * @param non-empty-list<string> $codes
     * @param string $exam DxRule::EXAM_SOURCE or DxRule::CALL_BACK_SOURCE
     */
    public static function exam(array $codes, string $exam): self
    {
        return new self(DxSource::Exam, $codes, [], $exam);
    }

    /**
     * @param non-empty-list<string> $reasons
     */
    public static function coder(array $reasons): self
    {
        return new self(DxSource::Coder, [], $reasons);
    }

    public function posts(): bool
    {
        return $this->source !== DxSource::Coder;
    }
}
