<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Console;

use KramKit\EuPriceHistory\Model\History;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Import extends Command
{
    /**
     * @param History $history
     */
    public function __construct(private readonly History $history)
    {
        parent::__construct();
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:price-history:import')
            ->setDescription('Preview or append gross price intervals for a customer group from a local CSV')
            ->addArgument('store', InputArgument::REQUIRED, 'Store view code')
            ->addArgument('sku', InputArgument::REQUIRED, 'Exact product SKU')
            ->addArgument('file', InputArgument::REQUIRED, 'Absolute CSV path')
            ->addOption('country', null, InputOption::VALUE_REQUIRED, 'Public destination DE, PL or FR', '')
            ->addOption('customer-group', null, InputOption::VALUE_REQUIRED, 'Magento customer group ID', '0')
            ->addOption('selection', null, InputOption::VALUE_REQUIRED, 'Exact bundle selection', '')
            ->addOption('currency', null, InputOption::VALUE_REQUIRED, 'Store currency code', '')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Commit the validated batch');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $context = [
            'country' => $input->getOption('country'),
            'customer_group_id' => $input->getOption('customer-group'),
            'currency' => $input->getOption('currency'),
            'selection' => $input->getOption('selection'),
        ];
        $report = $this->history->import(
            $input->getArgument('store'),
            $input->getArgument('sku'),
            $input->getArgument('file'),
            $input->getOption('apply'),
            $context
        );
        $output->writeln(json_encode($report, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        return Command::SUCCESS;
    }
}
