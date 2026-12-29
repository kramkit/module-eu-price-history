<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Console;

use KramKit\EuPriceHistory\Model\Review\CoverageFactory;
use Magento\Framework\App\Area;
use Magento\Framework\App\AreaList;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class Coverage extends Command
{
    /**
     * @param CoverageFactory $reports
     * @param State $state
     * @param AreaList $areas
     */
    public function __construct(
        private readonly CoverageFactory $reports,
        private readonly State $state,
        private readonly AreaList $areas
    ) {
        parent::__construct();
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:price-history:coverage')
            ->setDescription('Compare current group indexes with the last 30 UTC dates of observations')
            ->addArgument('store', InputArgument::REQUIRED, 'Exact store view code')
            ->addOption('groups', null, InputOption::VALUE_REQUIRED, 'Up to six comma-separated group IDs', '0')
            ->addOption('sku', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Up to 100 SKUs')
            ->addOption('after-id', null, InputOption::VALUE_REQUIRED, 'Resume after this catalog product ID', '0')
            ->addOption('attention', null, InputOption::VALUE_NONE, 'Omit current rows from the report');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->state->setAreaCode(Area::AREA_FRONTEND);
            $this->areas->getArea(Area::AREA_FRONTEND)->load(Area::PART_CONFIG);
            $report = $this->reports->create()->inspect(
                $input->getArgument('store'),
                explode(',', $input->getOption('groups'), 7),
                $input->getOption('sku'),
                $input->getOption('after-id')
            );
            if ($input->getOption('attention')) {
                $report['rows'] = array_values(array_filter(
                    $report['rows'],
                    static fn(array $row) => $row['status'] !== 'current'
                ));
            }
            $output->writeln(json_encode($report, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return $report['attention'] ? Command::INVALID : Command::SUCCESS;
        } catch (Throwable $error) {
            $reason = $error instanceof LocalizedException ? 'invalid_scope_or_options' : 'coverage_unavailable';
            $output->writeln(json_encode(['error' => $reason], JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return Command::FAILURE;
        }
    }
}
