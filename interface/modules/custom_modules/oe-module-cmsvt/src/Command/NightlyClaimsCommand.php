<?php

/**
 * Shows the claims ready to send tonight, by X12 partner, and the ones held. It sends nothing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace Cmsvt\OpenEMR\Modules\Customizations\Command;

use Cmsvt\OpenEMR\Modules\Customizations\Billing\Nightly\NightlyClaims;
use Cmsvt\OpenEMR\Modules\Customizations\Billing\Nightly\UnbilledClaimRepository;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class NightlyClaimsCommand extends Command
{
    public function __construct(private readonly EventDispatcherInterface $dispatcher)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('cmsvt:claims')
            ->setDescription('Count the claims ready to send, by X12 partner, and the ones held; sends nothing')
            ->addUsage('--site=default')
            ->addUsage('--site=default --through=2026-11-30 --list')
            ->addOption('site', null, InputOption::VALUE_REQUIRED, 'Name of site', 'default')
            ->addOption('through', null, InputOption::VALUE_REQUIRED, 'Last date of service to count, YYYY-MM-DD (default: all)')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Also list each held claim: patient-encounter, date, codes, why');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $through = $input->getOption('through') ?? '';
        if (!is_string($through) || ($through !== '' && !self::isDay($through))) {
            $output->writeln('<error>--through must be a date, YYYY-MM-DD.</error>');
            return Command::INVALID;
        }

        $claims = NightlyClaims::sort((new UnbilledClaimRepository())->all($through), $this->dispatcher);

        $total = ['claims' => 0, 'resubmitted' => 0, 'charges' => 0.0];
        $output->writeln(sprintf('%-32s %7s %7s %14s', 'Ready', 'claims', 'resent', 'charges'));
        foreach ($claims->byPartner() as $name => $file) {
            $output->writeln(self::line('  ' . $name, $file));
            $total['claims'] += $file['claims'];
            $total['resubmitted'] += $file['resubmitted'];
            $total['charges'] += $file['charges'];
        }
        $output->writeln(self::line('  Total', $total));

        $output->writeln('');
        $output->writeln(sprintf('%-32s %7d', 'Held', count($claims->held)));
        foreach ($claims->byReason() as $reason => $count) {
            $output->writeln(sprintf('  %-45s %5d', OutputFormatter::escape($reason), $count));
        }
        if ($input->getOption('list') === true) {
            $output->writeln('');
            foreach ($claims->held as ['claim' => $claim, 'reasons' => $reasons]) {
                $output->writeln(OutputFormatter::escape(sprintf(
                    '  %s %s %s: %s',
                    $claim->key(),
                    $claim->day,
                    implode(',', $claim->codes),
                    implode('; ', $reasons)
                )));
            }
        }
        $output->writeln('');
        $output->writeln('Nothing was sent.');

        return Command::SUCCESS;
    }

    /**
     * @param array{claims: int, resubmitted: int, charges: float} $file
     */
    private static function line(string $label, array $file): string
    {
        return OutputFormatter::escape(sprintf(
            '%-32s %7d %7d %14s',
            mb_strimwidth($label, 0, 32),
            $file['claims'],
            $file['resubmitted'],
            number_format($file['charges'], 2)
        ));
    }

    private static function isDay(string $value): bool
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $day !== false && $day->format('Y-m-d') === $value;
    }
}
