<?php

/**
 * Console command: put the unbilled visits of a patient's day on one encounter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\GiffordCharges\Command;

use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\MergeSkip;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\SameDayMerge;
use Cmsvt\OpenEMR\Modules\GiffordCharges\Post\SameDayMerger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Without --apply nothing is written. The counts name no patient and can be pasted;
 * --list adds claim ids and dates, and the --save file holds whole rows: both stay on
 * the server.
 */
final class MergeSameDayCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->setName('gifford:same-day-merge')
            ->setDescription('Put a patient\'s Gifford visits of one day, posted to separate encounters and not yet billed, on one encounter')
            ->addUsage('--site=2400')
            ->addUsage('--site=2400 --pid=1234 --apply --save=/tmp/gifford-same-day-merge.jsonl')
            ->addOption('site', null, InputOption::VALUE_REQUIRED, 'Name of site', 'default')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Merge; without it the command only counts what it would do')
            ->addOption('save', null, InputOption::VALUE_REQUIRED, 'With --apply: file, as the container sees it, that gets every row as it was before each merge')
            ->addOption('pid', null, InputOption::VALUE_REQUIRED, 'Only this patient (the first part of the claim id)')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Name each encounter by its claim id and date');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $apply = $input->getOption('apply') === true;
        $pid = $input->getOption('pid');
        if ($pid !== null && (!is_string($pid) || preg_match('/^[1-9]\d*$/', $pid) !== 1)) {
            $output->writeln('<error>--pid must be a patient id.</error>');
            return Command::INVALID;
        }
        $path = $input->getOption('save');
        $file = null;
        if ($apply) {
            if (!is_string($path) || $path === '') {
                $output->writeln('<error>--apply needs --save: the file that keeps the rows as they were.</error>');
                return Command::INVALID;
            }
            $file = is_writable(dirname($path)) ? fopen($path, 'ab') : false;
            if ($file === false) {
                $output->writeln('<error>The --save file cannot be written; nothing was changed.</error>');
                return Command::FAILURE;
            }
        }

        $outcomes = (new SameDayMerger())->run(
            $apply,
            $pid === null ? null : (int) $pid,
            $file === null ? null : static function (SameDayMerge $merge) use ($file): void {
                fwrite($file, json_encode($merge->saved, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
                fflush($file);
            }
        );
        if ($file !== null) {
            fclose($file);
        }

        $days = [];
        $merged = 0;
        $left = array_fill_keys(array_map(static fn (MergeSkip $skip): string => $skip->value, MergeSkip::cases()), 0);
        foreach ($outcomes as $outcome) {
            $days[$outcome->pid . ' ' . $outcome->dateOfService] = true;
            if ($outcome->skipped === null) {
                $merged++;
            } else {
                $left[$outcome->skipped->value]++;
            }
        }
        $output->writeln(sprintf(
            '%s %d patient-days have Gifford charges on more than one encounter.',
            $apply ? 'Done.' : 'Dry run, nothing written.',
            count($days)
        ));
        $output->writeln(sprintf('  %s onto the day\'s earlier encounter: %d', $apply ? 'merged' : 'would merge', $merged));
        $output->writeln(sprintf('  left alone: %d', array_sum($left)));
        foreach (array_filter($left) as $reason => $count) {
            $output->writeln(sprintf('    %4d  %s', $count, $reason));
        }
        if ($input->getOption('list') === true) {
            $output->writeln('');
            foreach ($outcomes as $outcome) {
                $output->writeln(sprintf(
                    '  %s  %d-%d  %s',
                    $outcome->dateOfService,
                    $outcome->pid,
                    $outcome->encounter,
                    $outcome->skipped === null
                        ? sprintf('%s %d-%d', $apply ? 'merged onto' : 'would merge onto', $outcome->pid, $outcome->into ?? 0)
                        : 'left: ' . $outcome->skipped->value
                ));
            }
        }

        return Command::SUCCESS;
    }
}
