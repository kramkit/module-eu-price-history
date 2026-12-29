<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Console;

use InvalidArgumentException;
use KramKit\EuPriceHistory\Model\Campaign\QuoteVerifier;
use KramKit\EuPriceHistory\Model\Review\PriceMatrixFactory;
use Magento\Framework\App\Area;
use Magento\Framework\App\AreaList;
use Magento\Framework\App\State;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class Compare extends Command
{
    /**
     * @param PriceMatrixFactory $matrices
     * @param State $state
     * @param AreaList $areas
     */
    public function __construct(
        private readonly PriceMatrixFactory $matrices,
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
        $this->setName('kramkit:price-history:compare')
            ->setDescription('Compare native single-line quotes and emit JSON lines without saving the quotes')
            ->addArgument('store', InputArgument::REQUIRED, 'Exact store view code')
            ->addArgument('sku', InputArgument::REQUIRED, 'Exact simple product SKU')
            ->addOption('groups', null, InputOption::VALUE_REQUIRED, 'Comma-separated customer group IDs', '0')
            ->addOption('quantities', null, InputOption::VALUE_REQUIRED, 'Comma-separated unit quantities', '1')
            ->addOption('country', null, InputOption::VALUE_REQUIRED, 'Destination country DE, PL or FR')
            ->addOption('currency', null, InputOption::VALUE_REQUIRED, 'Store currency code', '')
            ->addOption('code', null, InputOption::VALUE_REQUIRED, 'Also compare quotes using this coupon');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->state->setAreaCode(Area::AREA_FRONTEND);
            $this->areas->getArea(Area::AREA_FRONTEND)->load(Area::PART_CONFIG);
            $rows = $this->matrices->create()->compare(
                $input->getArgument('store'),
                $input->getArgument('sku'),
                $input->getOption('groups'),
                $input->getOption('quantities'),
                $input->getOption('country') ?? '',
                $input->getOption('currency'),
                $input->getOption('code')
            );
        } catch (InvalidArgumentException) {
            $rows = [['status' => 'invalid_options']];
        } catch (Throwable) {
            $rows = [['status' => 'comparison_unavailable']];
        }

        $exit = Command::SUCCESS;
        foreach ($rows as $row) {
            $output->writeln(json_encode($row, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            if ($row['status'] !== QuoteVerifier::MATCHED) {
                $exit = Command::INVALID;
            }
        }
        return $exit;
    }
}
