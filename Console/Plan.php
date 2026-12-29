<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Console;

use KramKit\EuPriceHistory\Model\PlanFile;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Plan extends Command
{
    /**
     * @param PlanFile $plans
     */
    public function __construct(private readonly PlanFile $plans)
    {
        parent::__construct();
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:price-history:plan')
            ->setDescription('Check a proposed catalog without writing prices. Output JSON lines and a summary.')
            ->addArgument('store', InputArgument::REQUIRED, 'Store view code')
            ->addArgument('file', InputArgument::REQUIRED, 'Absolute path to a plan CSV file')
            ->addOption('issues-only', null, InputOption::VALUE_NONE, 'Show held and invalid rows plus all counts');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $issuesOnly = $input->getOption('issues-only');
        $write = static function (array $row) use ($output, $issuesOnly): void {
            if ($issuesOnly && ($row['status'] ?? '') === 'supported') {
                return;
            }
            $output->writeln(json_encode($row, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        };
        $counts = $this->plans->run($input->getArgument('store'), $input->getArgument('file'), $write);
        $write(['summary' => $counts]);
        return array_keys($counts) === ['supported'] ? Command::SUCCESS : Command::INVALID;
    }
}
