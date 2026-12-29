<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Console;

use KramKit\EuPriceHistory\Model\Migration\Importer;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Migrate extends Command
{
    /**
     * @param Importer $importer
     */
    public function __construct(private readonly Importer $importer)
    {
        parent::__construct();
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:price-history:migrate')
            ->setDescription('Preview or migrate reviewed price evidence for multiple products in one store view')
            ->addArgument('store', InputArgument::REQUIRED, 'Exact active store view code')
            ->addArgument('file', InputArgument::REQUIRED, 'Absolute path to the extended evidence CSV')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Commit all validated new intervals');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $report = $this->importer->run(
            $input->getArgument('store'),
            $input->getArgument('file'),
            $input->getOption('apply')
        );
        $output->writeln(json_encode($report, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        return Command::SUCCESS;
    }
}
