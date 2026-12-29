<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Console;

use InvalidArgumentException;
use KramKit\EuPriceHistory\Model\Monitor\ScannerFactory;
use Magento\Framework\App\Area;
use Magento\Framework\App\AreaList;
use Magento\Framework\App\State;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class Monitor extends Command
{
    private const DEFAULT_LIMIT = '25';
    private const MAX_LIMIT = 100;
    private const MAX_CAMPAIGN_ID = '18446744073709551615';

    /**
     * @param ScannerFactory $scanners
     * @param State $state
     * @param AreaList $areas
     */
    public function __construct(
        private readonly ScannerFactory $scanners,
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
        $this->setName('kramkit:price-history:monitor')
            ->setDescription('Audit live approved campaigns against the store and a native quote for each audience')
            ->addArgument('store', InputArgument::REQUIRED, 'Exact store view code')
            ->addOption('campaign-id', null, InputOption::VALUE_REQUIRED, 'Audit one live campaign by ID')
            ->addOption('after-id', null, InputOption::VALUE_REQUIRED, 'Resume after this campaign ID')
            ->addOption(
                'limit',
                null,
                InputOption::VALUE_REQUIRED,
                'Live campaign limit from 1 to 100',
                self::DEFAULT_LIMIT
            );
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $time = time();
        $report = [
            'format' => 1,
            'store' => null,
            'as_of_utc' => gmdate('Y-m-d\TH:i:s\Z', $time),
            'campaign_id' => null,
            'after_id' => null,
            'limit' => null,
            'candidates_examined' => 0,
            'scanned' => 0,
            'affected' => 0,
            'incomplete_campaigns' => 0,
            'complete' => false,
            'next_after_id' => null,
            'errors' => [],
            'findings' => [],
        ];
        try {
            $store = $input->getArgument('store');
            $limit = $input->getOption('limit');
            $campaignId = $this->id($input->getOption('campaign-id'));
            $afterId = $this->id($input->getOption('after-id'));
        } catch (InvalidArgumentException) {
            $report['errors'][] = 'invalid_options';
            return $this->write($output, $report);
        }
        if (!preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $store) || !preg_match('/\A[1-9][0-9]{0,2}\z/', $limit)
            || (int)$limit > self::MAX_LIMIT || ($campaignId !== null && $afterId !== null)
        ) {
            $report['errors'][] = 'invalid_options';
            return $this->write($output, $report);
        }
        $report['campaign_id'] = $campaignId;
        $report['after_id'] = $afterId;
        $report['limit'] = (int)$limit;

        try {
            $this->state->setAreaCode(Area::AREA_FRONTEND);
            $this->areas->getArea(Area::AREA_FRONTEND)->load(Area::PART_CONFIG);
            $report = array_replace(
                $report,
                $this->scanners->create()->scan(
                    $store,
                    gmdate('Y-m-d H:i:s', $time),
                    (int)$limit,
                    $campaignId,
                    $afterId
                )
            );
        } catch (Throwable) {
            $report['errors'][] = 'monitor_unavailable';
        }
        return $this->write($output, $report);
    }

    /**
     * Validate an unsigned database ID without truncating it to a PHP integer.
     *
     * @param string|null $id
     * @return string|null
     */
    private function id(?string $id): ?string
    {
        if ($id !== null && (!preg_match('/\A[1-9][0-9]{0,19}\z/', $id)
            || (strlen($id) === 20 && strcmp($id, self::MAX_CAMPAIGN_ID) > 0))
        ) {
            throw new InvalidArgumentException();
        }
        return $id;
    }

    /**
     * Write a single machine-readable report and prioritize incomplete work in the exit code.
     *
     * @param OutputInterface $output
     * @param array $report
     * @return int
     */
    private function write(OutputInterface $output, array $report): int
    {
        $output->writeln(json_encode($report, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        return !$report['complete'] ? Command::INVALID : ($report['affected'] ? Command::FAILURE : Command::SUCCESS);
    }
}
