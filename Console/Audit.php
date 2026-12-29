<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Console;

use KramKit\EuPriceHistory\Model\Campaign\Proof;
use KramKit\EuPriceHistory\Model\Campaign\Records;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem\Driver\File;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Audit extends Command
{
    /**
     * @param Records $records
     * @param Proof $proof
     * @param File $file
     */
    public function __construct(
        private readonly Records $records,
        private readonly Proof $proof,
        private readonly File $file
    ) {
        parent::__construct();
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('kramkit:price-history:audit')
            ->setDescription('Inspect capture health, export a campaign or replay archived evidence')
            ->addArgument('operation', InputArgument::REQUIRED, 'health, export or replay')
            ->addArgument('value', InputArgument::OPTIONAL, 'Campaign ID for export or absolute local path for replay');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $value = (string)$input->getArgument('value');
        $result = match ($input->getArgument('operation')) {
            'health' => $this->records->health(),
            'export' => $this->records->load((int)$value),
            'replay' => $this->replay($value),
            default => throw new LocalizedException(__('Choose health, export or replay.')),
        };
        $output->writeln(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), OutputInterface::OUTPUT_RAW);
        return Command::SUCCESS;
    }

    /**
     * Replay a locally exported campaign archive.
     *
     * @param string $path
     * @return array
     */
    private function replay(string $path): array
    {
        if (!str_starts_with($path, '/') || !$this->file->isFile($path)
            || $this->file->stat($path)['size'] > 33554432
        ) {
            throw new LocalizedException(__('Use a local campaign record of at most 32 MiB.'));
        }
        return $this->proof->replay(json_decode($this->file->fileGetContents($path), true, 64, JSON_THROW_ON_ERROR));
    }
}
