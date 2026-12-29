<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model;

use Generator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem\Driver\File;

class EvidenceFile
{
    private const HEADER = ['store', 'sku', 'currency', 'from_utc', 'until_utc', 'gross_price', 'source'];
    private const EXTENDED_HEADER = [...self::HEADER, 'country', 'selection'];
    private const GROUP_HEADER = [...self::EXTENDED_HEADER, 'customer_group_id'];
    private const MIGRATION_BYTES = 16 * 1024 * 1024;
    private const MIGRATION_RECORDS = 50000;
    private const RECORD_BYTES = 4096;

    /**
     * @param Input $input
     * @param File $files
     */
    public function __construct(private readonly Input $input, private readonly File $files)
    {
    }

    /**
     * Validate one complete CSV before any database changes.
     *
     * @param string $path
     * @param string $store
     * @param string $sku
     * @param string $currency
     * @param string $now
     * @param string[] $context Expected market and bundle selection for extended evidence rows.
     * @return array[]
     */
    public function read(
        string $path,
        string $store,
        string $sku,
        string $currency,
        string $now,
        array $context = []
    ): array {
        if (!str_starts_with($path, '/') || !$this->files->isFile($path)
            || $this->files->stat($path)['size'] > 2097152
        ) {
            throw new LocalizedException(__('Use an absolute path to a local CSV file of at most 2 MiB.'));
        }
        $handle = $this->files->fileOpen($path, 'rb');
        try {
            $header = count($context) === 3 ? self::GROUP_HEADER : ($context ? self::EXTENDED_HEADER : self::HEADER);
            if ($this->files->fileGetCsv($handle, 0, ',', '"', '') !== $header) {
                throw new LocalizedException(__('The CSV header must be %1.', implode(',', $header)));
            }
            $rows = [];
            while (($fields = $this->files->fileGetCsv($handle, 0, ',', '"', '')) !== false) {
                if (count($rows) >= 5000) {
                    throw new LocalizedException(__('Import at most 5,000 intervals at a time.'));
                }
                try {
                    if ($context && array_splice($fields, 7) !== $context) {
                        throw new LocalizedException(__('Check the country, selection and customer group.'));
                    }
                    $rows[] = $this->interval($fields, [$store, $sku, $currency], $now);
                } catch (LocalizedException $error) {
                    throw new LocalizedException(__('CSV record %1. %2', count($rows) + 2, $error->getMessage()));
                }
            }
        } finally {
            $this->files->fileClose($handle);
        }
        if (!$rows) {
            throw new LocalizedException(__('Supply at least one price interval.'));
        }
        usort($rows, fn(array $a, array $b) => $a['from_utc'] <=> $b['from_utc']);
        return $rows;
    }

    /**
     * Read and normalize bounded migration records before opening the write transaction.
     *
     * @param string $path Absolute path to a local evidence export.
     * @param string $store Exact store code for every CSV record.
     * @param string $now
     * @return Generator<int, array>
     */
    public function readMigration(string $path, string $store, string $now): Generator
    {
        if (!str_starts_with($path, '/') || !$this->files->isFile($path)
            || $this->files->stat($path)['size'] > self::MIGRATION_BYTES
        ) {
            throw new LocalizedException(__('Use an absolute path to a local CSV file of at most 16 MiB.'));
        }
        $handle = $this->files->fileOpen($path, 'rb');
        try {
            $csv = $this->files->fileRead($handle, self::MIGRATION_BYTES + 1);
        } finally {
            $this->files->fileClose($handle);
        }
        $bytes = strlen($csv);
        if ($bytes > self::MIGRATION_BYTES) {
            throw new LocalizedException(__('Import at most 16 MiB in one migration.'));
        }
        $end = strpos($csv, "\n");
        $end = $end === false ? $bytes : $end;
        $header = substr($csv, 0, $end);
        if (str_starts_with($header, "\xEF\xBB\xBF")) {
            $header = substr($header, 3);
        }
        $columns = $this->migrationFields($header);
        if ($columns !== self::EXTENDED_HEADER && $columns !== self::GROUP_HEADER) {
            throw new LocalizedException(__(
                'Use the header %1 with an optional final customer_group_id column.',
                implode(',', self::EXTENDED_HEADER)
            ));
        }
        $record = 1;
        for ($start = $end + 1; $start < $bytes; $start = $end + 1) {
            $end = strpos($csv, "\n", $start);
            $end = $end === false ? $bytes : $end;
            ++$record;
            if ($record > self::MIGRATION_RECORDS + 1) {
                throw new LocalizedException(__('Import at most 50,000 records in one migration.'));
            }
            try {
                $line = substr($csv, $start, $end - $start);
                yield $record => $this->migrationRow($line, $store, $now, count($columns));
            } catch (LocalizedException $error) {
                throw new LocalizedException(__('CSV record %1. %2', $record, $error->getMessage()), $error);
            }
        }
        if ($record === 1) {
            throw new LocalizedException(__('Supply at least one price interval.'));
        }
    }

    /**
     * Parse an RFC-style CSV record with all evidence fields on one line.
     *
     * @param string $line
     * @return array
     */
    private function migrationFields(string $line): array
    {
        if (strlen($line) >= self::RECORD_BYTES) {
            return [];
        }
        if (str_ends_with($line, "\r")) {
            $line = substr($line, 0, -1);
        }
        // All supported evidence values are single-line. Check quotes before decoding the fields.
        $field = '(?:[^",\r\n]*|"(?:[^"\r\n]|"")*")';
        if ($line === '' || !preg_match('/\A' . $field . '(?:,' . $field . ')*\z/', $line)) {
            return [];
        }
        return str_getcsv($line, ',', '"', '');
    }

    /**
     * Normalize one scoped ledger record from the multi-product export.
     *
     * @param string $line
     * @param string $store
     * @param string $now
     * @param int $count
     * @return array
     */
    private function migrationRow(string $line, string $store, string $now, int $count): array
    {
        $fields = $this->migrationFields($line);
        if (count($fields) !== $count) {
            throw new LocalizedException($count === 9
                ? __('Supply nine CSV fields on one line with valid quoting.')
                : __('Supply ten CSV fields including the customer group ID.'));
        }
        if ($fields[0] !== $store) {
            throw new LocalizedException(__('The store view must match the exact command argument "%1".', $store));
        }
        if (!preg_match('/\A[^\p{Cc}]{1,64}\z/u', $fields[1])) {
            throw new LocalizedException(__('Use an exact SKU of 1 to 64 characters.'));
        }
        if (!preg_match('/\A[A-Z]{3}\z/', $fields[2])) {
            throw new LocalizedException(__('Supply the currency as a three-letter uppercase code.'));
        }
        return [
            'sku' => $fields[1],
            'currency' => $fields[2],
            'country' => $fields[7],
            'selection' => $fields[8],
            'customer_group_id' => (new GroupId($fields[9] ?? 0))->value,
            'interval' => $this->interval(array_slice($fields, 0, 7), array_slice($fields, 0, 3), $now),
        ];
    }

    /**
     * Normalize a single historical gross price record.
     *
     * @param array $fields
     * @param array $scope
     * @param string $now
     * @return array
     */
    private function interval(array $fields, array $scope, string $now): array
    {
        if (count($fields) !== count(self::HEADER) || array_slice($fields, 0, 3) !== $scope) {
            throw new LocalizedException(__('Check column count, store view, exact SKU and currency.'));
        }
        $from = $this->input->time($fields[3]);
        $until = $this->input->time($fields[4]);
        if ($from >= $until || $until > $now) {
            throw new LocalizedException(__('Each interval must have positive duration and end by the current time.'));
        }
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:\/-]{0,127}\z/', $fields[6])) {
            throw new LocalizedException(__('Use a short evidence reference such as ERP/batch-72.'));
        }
        return [
            'from_utc' => $from,
            'until_utc' => $until,
            'gross_price' => $this->input->price($fields[5]),
            'source' => $fields[6],
        ];
    }
}
