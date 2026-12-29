<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Console;

use KramKit\EuPriceHistory\Model\History;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Check extends Command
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
        $this->setName('kramkit:price-history:check')
            ->setDescription('Check a proposed reduction against the preceding 30 days of documented prices')
            ->addArgument('store', InputArgument::REQUIRED, 'Store view code')
            ->addArgument('sku', InputArgument::REQUIRED, 'Exact product SKU')
            ->addArgument('start', InputArgument::REQUIRED, 'Reduction start in UTC, e.g. 2026-11-27T09:00:00Z')
            ->addArgument('offer', InputArgument::REQUIRED, 'Proposed gross unit price in base currency')
            ->addOption('country', null, InputOption::VALUE_REQUIRED, 'Public destination DE, PL or FR', '')
            ->addOption('customer-group', null, InputOption::VALUE_REQUIRED, 'Magento customer group ID', '0')
            ->addOption('selection', null, InputOption::VALUE_REQUIRED, 'Exact bundle selection', '')
            ->addOption('currency', null, InputOption::VALUE_REQUIRED, 'Store currency code', '')
            ->addOption('policy', null, InputOption::VALUE_REQUIRED, 'Market policy JSON object')
            ->addOption('claim', null, InputOption::VALUE_REQUIRED, 'Advertised percentage, e.g. 15.25');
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
        $policy = $context['country'] === '' ? [] : ['market' => $context['country'], 'version' => '1'];
        if ($input->getOption('policy') !== null) {
            $policy = json_decode($input->getOption('policy'), true, 16, JSON_THROW_ON_ERROR);
        }
        $report = $this->history->check(
            $input->getArgument('store'),
            $input->getArgument('sku'),
            $input->getArgument('start'),
            $input->getArgument('offer'),
            $input->getOption('claim'),
            $policy,
            $context
        );
        $output->writeln(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), OutputInterface::OUTPUT_RAW);
        return $report['status'] === 'supported' ? Command::SUCCESS : Command::INVALID;
    }
}
