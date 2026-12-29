<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model;

use KramKit\EuPriceHistory\Model\Review\Guidance;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem\Driver\File;

class PlanFile
{
    private const HEADER = ['sku', 'start', 'offer', 'claim', 'country', 'currency', 'selection'];

    /**
     * @param File $files
     * @param History $history
     * @param Guidance $guidance
     */
    public function __construct(
        private readonly File $files,
        private readonly History $history,
        private readonly Guidance $guidance
    ) {
    }

    /**
     * Stream campaign price checks and return counts grouped by decision status.
     *
     * @param string $store
     * @param string $path Absolute path to the campaign CSV.
     * @param callable $emit Receives one result per CSV record.
     * @return array<string, int>
     */
    public function run(string $store, string $path, callable $emit): array
    {
        if (!str_starts_with($path, '/') || !$this->files->isFile($path)) {
            throw new LocalizedException(__('Use an absolute path to the campaign CSV.'));
        }
        $handle = $this->files->fileOpen($path, 'rb');
        $counts = [];
        $line = 1;
        try {
            $header = $this->files->fileGetCsv($handle, 0, ',', '"', '');
            if ($header !== self::HEADER && $header !== [...self::HEADER, 'customer_group_id']) {
                throw new LocalizedException(__(
                    'Use the campaign header %1 with an optional final customer_group_id column.',
                    implode(',', self::HEADER)
                ));
            }
            $batch = [];
            $publish = static function (int $record, array $data) use ($emit, &$counts): void {
                $emit(['record' => $record] + $data);
                $status = $data['status'];
                $counts[$status] = ($counts[$status] ?? 0) + 1;
            };
            while (($fields = $this->files->fileGetCsv($handle, 0, ',', '"', '')) !== false) {
                $batch[++$line] = $fields;
                if (count($batch) === 100) {
                    $this->process($store, $batch, $publish, $header);
                    $batch = [];
                }
            }
            $this->process($store, $batch, $publish, $header);
        } finally {
            $this->files->fileClose($handle);
        }
        if (!$counts) {
            throw new LocalizedException(__('The plan contains no products.'));
        }
        return $counts;
    }

    /**
     * Read compatible rows together, keeping the original CSV order and individual error handling.
     *
     * @param string $store
     * @param array $batch
     * @param callable $publish
     * @param array $header
     * @return void
     */
    private function process(string $store, array $batch, callable $publish, array $header): void
    {
        $groups = [];
        $audiences = [];
        $results = [];
        foreach ($batch as $line => $fields) {
            if (!preg_match('//u', implode(',', $fields))) {
                $results[$line] = [
                    'status' => 'invalid', 'sku' => '',
                    'reason' => (string)__('Use valid UTF-8 for all campaign fields.'),
                ];
                continue;
            }
            if (count($fields) !== count($header)) {
                $results[$line] = [
                    'status' => 'invalid', 'sku' => $fields[0] ?? '',
                    'reason' => (string)__('Check the number of campaign columns.'),
                ];
                continue;
            }
            $row = array_combine($header, $fields);
            try {
                $group = (new GroupId($row['customer_group_id'] ?? 0))->value;
            } catch (LocalizedException $error) {
                $results[$line] = ['status' => 'invalid', 'sku' => $row['sku'], 'reason' => $error->getMessage()];
                continue;
            }
            if (array_key_exists('customer_group_id', $row)) {
                $audiences[$line] = $group;
            }
            $key = json_encode(
                [$row['start'], $row['country'], $row['currency'], $row['selection'], $group],
                JSON_THROW_ON_ERROR
            );
            $groups[$key][$line] = $row;
        }
        foreach ($groups as $plans) {
            $results += $this->evaluate($store, $plans);
        }
        foreach (array_keys($batch) as $line) {
            if (isset($audiences[$line])) {
                $results[$line]['customer_group_id'] = $audiences[$line];
            }
            $publish($line, $this->report($results[$line]));
        }
    }

    /**
     * Fall back to one check per record for dense histories or a shared validation failure.
     *
     * @param string $store
     * @param array $plans
     * @return array
     */
    private function evaluate(string $store, array $plans): array
    {
        if (count($plans) > 1) {
            try {
                $results = $this->history->planBatch($store, $plans);
                if ($results !== null) {
                    return $results;
                }
                $middle = intdiv(count($plans), 2);
                return $this->evaluate($store, array_slice($plans, 0, $middle, true))
                    + $this->evaluate($store, array_slice($plans, $middle, null, true));
            } catch (LocalizedException $error) {
                return $this->individual($store, $plans);
            }
        }
        return $this->individual($store, $plans);
    }

    /**
     * Repeat single-product validation to preserve each record's own diagnostic.
     *
     * @param string $store
     * @param array $plans
     * @return array
     */
    private function individual(string $store, array $plans): array
    {
        $results = [];
        foreach ($plans as $line => $row) {
            $policy = $row['country'] === '' ? [] : ['market' => $row['country'], 'version' => '1'];
            try {
                $results[$line] = $this->history->check(
                    $store,
                    $row['sku'],
                    $row['start'],
                    $row['offer'],
                    $row['claim'],
                    $policy,
                    $row,
                    false
                );
            } catch (LocalizedException $error) {
                $results[$line] = ['status' => 'invalid', 'sku' => $row['sku'], 'reason' => $error->getMessage()];
            }
        }
        return $results;
    }

    /**
     * Include the exact reference dates while keeping sources and internal records out of the report.
     *
     * @param array $result
     * @return array
     */
    private function report(array $result): array
    {
        $report = array_intersect_key($result, array_flip([
            'status', 'sku', 'currency', 'prior_price', 'percent_floor', 'max_possible_percent',
            'gap_from_utc', 'gap_until_utc', 'policy_reason', 'reason', 'country', 'selection',
            'unconfirmed_price', 'unconfirmed_at_utc', 'customer_group_id',
        ]));
        if (isset($result['evidence'])) {
            $report['reference_from_utc'] = max($result['from_utc'], $result['evidence']['from_utc']);
            $report['reference_until_utc'] = min($result['until_utc'], $result['evidence']['until_utc']);
        }
        if (isset($result['prior_price'], $result['claimed_percent'])) {
            $limit = $this->guidance->ceiling($result['prior_price'], $result['claimed_percent']);
            if ($limit !== null) {
                $report['price_ceiling_for_claim'] = $limit;
            } else {
                $report['price_target_unavailable'] = true;
            }
        }
        return $report;
    }
}
