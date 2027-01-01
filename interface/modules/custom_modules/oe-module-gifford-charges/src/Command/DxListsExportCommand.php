<?php

/**
 * Write the coders' lists out as the file the diagnosis suggestion runs read.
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
 * Prints the lists file (JSON, the shape gifford-dx-lists.py writes) with the Medicare exam
 * lists as they are on Fees > Gifford Dx Lists now, for the caller to redirect to where the
 * suggestion runs read it: dx_compare.php --lists, gifford:dx-import --lists and
 * /home/rri/gifford-dx-lists.json. Nothing but the file goes to standard output. No patient
 * data.
 */
final class DxListsExportCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->setName('gifford:dx-lists-export')
            ->setDescription("Print the coders' lists as the lists file the diagnosis suggestion runs read")
            ->addUsage('--site=2400 > gifford-dx-lists.json')
            ->addOption('site', null, InputOption::VALUE_REQUIRED, 'Name of site', 'default');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $lists = (new ExamLists())->export(ServiceContainer::getClock()->now());
        if ($lists === null) {
            $output->writeln('<error>The lists were never loaded on this site: run gifford:dx-lists-import first.</error>');
            return Command::FAILURE;
        }
        $output->writeln(json_encode($lists, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
