<?php

/**
 * CLI command to show how an encounter's claim went out and what came back for it
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026-2027 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Command;

use OpenEMR\Billing\ClaimFiles\ClaimFileFinder;
use OpenEMR\Billing\ClaimFiles\ClaimFileKind;
use OpenEMR\Billing\ClaimFiles\ClaimVersionRepository;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\IGlobalsAware;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ClaimShowCommand extends Command implements IGlobalsAware
{
    private ?OEGlobalsBag $globalsBag = null;

    public function __construct(private readonly ?ClaimVersionRepository $repository = null)
    {
        parent::__construct();
    }

    public function setGlobalsBag(OEGlobalsBag $globalsBag): void
    {
        $this->globalsBag = $globalsBag;
    }

    public function getGlobalsBag(): OEGlobalsBag
    {
        return $this->globalsBag ??= OEGlobalsBag::getInstance();
    }

    protected function configure(): void
    {
        $this
            ->setName('billing:claim-show')
            ->setDescription("Show an encounter's claim as it was sent (837) and what came back for it (835, 277); changes nothing")
            ->addUsage('--site=default 1234')
            ->addArgument('encounter', InputArgument::REQUIRED, 'Encounter number')
            // bin/console reads --site before bootstrapping; declared here so it's accepted.
            ->addOption('site', null, InputOption::VALUE_REQUIRED, 'Name of site', 'default');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $encounter = $input->getArgument('encounter');
        if (!is_string($encounter) || !ctype_digit($encounter)) {
            $output->writeln('<error>The encounter must be a number.</error>');
            return Command::INVALID;
        }

        $repository = $this->repository ?? new ClaimVersionRepository();
        $claimId = $repository->claimId((int) $encounter);
        if ($claimId === null) {
            $output->writeln('<error>There is no encounter ' . $encounter . ' on this site.</error>');
            return Command::FAILURE;
        }

        $output->writeln('<info>Claim history</info>');
        $versions = $repository->versions($claimId);
        foreach ($versions as $version) {
            $details = [
                $version->version,
                $version->billTime,
                $version->statusLabel(),
                trim($version->payerLevelLabel() . ' ' . $version->payerName),
                $version->target,
                $version->isDenied() && $version->processFile !== '' ? 'reason ' . $version->processFile : $version->processFile,
            ];
            $output->writeln('  ' . OutputFormatter::escape(implode('  ', array_filter($details, static fn(int|string $detail): bool => $detail !== ''))));
        }
        if ($versions === []) {
            $output->writeln('  never billed');
        }

        $directory = $this->getGlobalsBag()->getString('OE_SITE_DIR') . '/documents';
        $search = (new ClaimFileFinder($directory))->find($claimId);
        foreach (ClaimFileKind::cases() as $kind) {
            $output->writeln(['', '<info>' . $kind->label() . '</info>']);
            $found = $search->ofKind($kind);
            foreach ($found as ['file' => $file, 'excerpts' => $excerpts]) {
                $output->writeln(OutputFormatter::escape(
                    '  ' . implode(', ', $file->paths) . ' (' . $file->modified->format('Y-m-d H:i') . ')'
                ));
                foreach ($excerpts as $excerpt) {
                    foreach ($excerpt->segments as $segment) {
                        $output->writeln('    ' . OutputFormatter::escape($segment));
                    }
                }
            }
            if ($found === []) {
                $output->writeln('  none found');
            }
        }

        if ($search->archives > 0) {
            $output->writeln(['', '<comment>Not searched: ' . $search->archives . ' zip archive(s) of older files.</comment>']);
        }
        if ($search->unreadable !== []) {
            $output->writeln(['', '<comment>Could not be read:</comment>']);
            foreach ($search->unreadable as $path) {
                $output->writeln('  ' . OutputFormatter::escape($path));
            }
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
