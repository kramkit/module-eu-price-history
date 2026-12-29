<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Console;

use KramKit\EuPriceHistory\Model\GroupId;
use KramKit\EuPriceHistory\Model\SamplerFactory;
use Magento\Framework\App\Area;
use Magento\Framework\App\AreaList;
use Magento\Framework\App\State;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Capture extends Command
{
    /**
     * @param SamplerFactory $sampler
     * @param State $state
     * @param AreaList $areas
     */
    public function __construct(
        private readonly SamplerFactory $sampler,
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
        $this->setName('kramkit:price-history:capture')
            ->setDescription('Capture guest prices or record diagnostic price changes for a signed-in group')
            ->addArgument('store', InputArgument::REQUIRED, 'Store view code')
            ->addOption('customer-group', null, InputOption::VALUE_REQUIRED, 'Group ID for index diagnostics only');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->state->setAreaCode(Area::AREA_FRONTEND);
        $this->areas->getArea(Area::AREA_FRONTEND)->load(Area::PART_CONFIG);
        $sampler = $this->sampler->create();
        $store = $input->getArgument('store');
        $group = $input->getOption('customer-group');
        $report = $group === null ? $sampler->capture($store)
            : $sampler->observeGroup($store, (new GroupId($group))->value);
        $output->writeln(json_encode($report, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        return Command::SUCCESS;
    }
}
