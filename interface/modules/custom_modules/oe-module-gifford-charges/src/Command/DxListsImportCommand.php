<?php

/**
 * Load the coders' lists file into the site, for Fees > Gifford Dx Lists.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Command;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Dx\ExamLists;
use OpenEMR\BC\ServiceContainer;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The file is the one gifford-dx-lists.py writes from the coders' workbook, or one this
 * site exported. Run once to start with: the Medicare exam lists are then the coders' to
 * edit on the page, and a later run leaves them alone unless --replace-exams is given. VT
 * Medicaid's two lists and the quick-pick list are replaced by the file's on every run, which
 * is how a new Medicaid list is brought in. No patient data. Prints counts only.
 */
final class DxListsImportCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->setName('gifford:dx-lists-import')
            ->setDescription("Load the coders' lists file (gifford-dx-lists.json) for Fees > Gifford Dx Lists")
            ->addUsage('--site=2400 --lists=/tmp/gifford-dx-lists.json')
            ->addOption('site', null, InputOption::VALUE_REQUIRED, 'Name of site', 'default')
            ->addOption('lists', null, InputOption::VALUE_REQUIRED, 'Path of the lists file, as the container sees it')
            ->addOption('replace-exams', null, InputOption::VALUE_NONE, "Replace the Medicare exam lists on file with the file's (edits made on the page are lost)");
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $path = $input->getOption('lists');
        if (!is_string($path) || !is_file($path)) {
            $output->writeln('<error>--lists must name the lists file.</error>');
            return Command::INVALID;
        }
        $json = file_get_contents($path);
        $data = $json === false ? null : json_decode($json, true);
        if (!is_array($data) || !is_array($data['not_primary'] ?? null) || !is_array($data['unspecified'] ?? null) || !is_array($data['exams'] ?? null)) {
            $output->writeln('<error>--lists is not a lists file from gifford-dx-lists.py.</error>');
            return Command::FAILURE;
        }
        $result = (new ExamLists())->import(
            $data,
            $input->getOption('replace-exams') === true,
            basename($path),
            0,
            ServiceContainer::getClock()->now()
        );
        $output->writeln('Loaded as in the file: ' . implode(', ', $result['parts']) . '.');
        $output->writeln($result['kept']
            ? 'The Medicare exam lists on file were left as they are (--replace-exams replaces them).'
            : sprintf('Medicare exam lists: %d exams, %d codes and ranges, %d notes.', $result['exams'], $result['codes'], $result['notes']));
        if ($result['unconverted'] > 0) {
            $output->writeln(sprintf(
                "%d codes the workbook marks with an asterisk have no rule made from it: set it on Fees > Gifford Dx Lists (the exam's note says what the asterisk means).",
                $result['unconverted']
            ));
        }

        return Command::SUCCESS;
    }
}
