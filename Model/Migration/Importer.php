<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Migration;

use KramKit\EuPriceHistory\Model\Campaign\Records;
use KramKit\EuPriceHistory\Model\Catalog;
use KramKit\EuPriceHistory\Model\EvidenceFile;
use KramKit\EuPriceHistory\Model\Ledger;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Throwable;

class Importer
{
    private const BATCH_SIZE = 100;

    /**
     * @param ResourceConnection $resource
     * @param Catalog $catalog
     * @param EvidenceFile $file
     * @param Ledger $ledger
     * @param Records $campaigns
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Catalog $catalog,
        private readonly EvidenceFile $file,
        private readonly Ledger $ledger,
        private readonly Records $campaigns
    ) {
    }

    /**
     * Preview or atomically append one store view's reviewed evidence.
     *
     * @param string $code Store view code.
     * @param string $path Absolute CSV path.
     * @param bool $apply
     * @return array
     */
    public function run(string $code, string $path, bool $apply = false): array
    {
        $time = gmdate('Y-m-d H:i:s');
        $store = $this->catalog->store($code);
        $currencies = $this->catalog->currencies($code, $store['currency']);
        [$bySku, $records, $scopeCount] = $this->groupFile($path, $code, $time, $currencies, $store);

        $db = $this->resource->getConnection();
        $new = 0;
        $db->beginTransaction();
        try {
            $work = $this->resolveProducts($store, $bySku);
            foreach (array_chunk($work, self::BATCH_SIZE, true) as $batch) {
                if ($apply) {
                    $this->lockProducts($store, $batch);
                }
                $scopes = [];
                foreach ($batch as ['scopes' => $productScopes]) {
                    foreach ($productScopes as $scope) {
                        $scopes[] = $scope;
                    }
                }
                foreach (array_chunk($scopes, self::BATCH_SIZE) as $groups) {
                    $new += $this->migrateGroups($store, $groups, $time, $apply);
                }
            }
            $db->commit();
        } catch (Throwable $error) {
            $db->rollBack();
            throw $error;
        }

        return [
            'store' => $code,
            'mode' => $apply ? 'applied' : 'preview',
            'products' => count($bySku),
            'scopes' => $scopeCount,
            'records' => $records,
            'new_intervals' => $new,
            'unchanged' => $records - $new,
        ];
    }

    /**
     * Validate CSV contents and index intervals by the exact product and offer context.
     *
     * @param string $path
     * @param string $store
     * @param string $time
     * @param string[] $currencies
     * @param array $scope
     * @return array
     */
    private function groupFile(string $path, string $store, string $time, array $currencies, array $scope): array
    {
        $bySku = [];
        $contexts = [];
        $records = 0;
        $scopes = 0;
        foreach ($this->file->readMigration($path, $store, $time) as $record => $row) {
            $sku = $row['sku'];
            $context = array_intersect_key($row, array_flip([
                'country', 'currency', 'selection', 'customer_group_id',
            ]));
            $key = implode("\0", $context);
            if (!isset($contexts[$key])) {
                try {
                    $this->catalog->validateContext($context, $currencies);
                    $this->catalog->validateGroup($context, $scope);
                } catch (LocalizedException $error) {
                    throw $this->recordError($record, $sku, $error);
                }
                $contexts[$key] = true;
            }
            if (!isset($bySku[$sku][$key])) {
                $bySku[$sku][$key] = ['context' => $context, 'rows' => []];
                ++$scopes;
            }
            $bySku[$sku][$key]['rows'][$record] = $row['interval'];
            ++$records;
        }
        return [$bySku, $records, $scopes];
    }

    /**
     * Resolve product identities in batches and order the work by product ID.
     *
     * @param array $store
     * @param array $bySku
     * @return array[]
     */
    private function resolveProducts(array $store, array $bySku): array
    {
        $work = [];
        foreach (array_chunk($bySku, self::BATCH_SIZE, true) as $batch) {
            $products = $this->catalog->products($store, array_map('strval', array_keys($batch)));
            foreach ($batch as $sku => $groups) {
                $sku = (string)$sku;
                $product = $products[$sku] ?? [];
                $scopes = [];
                foreach ($groups as ['context' => $context, 'rows' => $rows]) {
                    try {
                        $scope = $this->catalog->productScope($store, $sku, $context, $product);
                    } catch (LocalizedException $error) {
                        throw $this->recordError(array_key_first($rows), $sku, $error);
                    }
                    uasort($rows, static fn(array $a, array $b) => $a['from_utc'] <=> $b['from_utc']);
                    $scopes[] = ['scope' => $scope, 'rows' => $rows];
                }
                $work[(int)$product['product_id']] = ['product' => $product, 'scopes' => $scopes];
            }
        }
        ksort($work, SORT_NUMERIC);
        return $work;
    }

    /**
     * Recheck identity and website assignment under the same locks as single-SKU writes.
     *
     * @param array $store
     * @param array[] $batch
     * @return void
     */
    private function lockProducts(array $store, array $batch): void
    {
        $locked = $this->catalog->products($store, [], true, array_keys($batch));
        foreach ($batch as ['product' => $product, 'scopes' => $scopes]) {
            $sku = $product['sku'];
            if (($locked[$sku] ?? []) !== $product) {
                $error = new LocalizedException(__('The product or its website assignment changed during migration.'));
                throw $this->recordError(array_key_first($scopes[0]['rows']), $sku, $error);
            }
        }
    }

    /**
     * Reconcile and optionally append one batch within the file's transaction.
     *
     * @param array $store
     * @param array[] $groups
     * @param string $time
     * @param bool $apply
     * @return int
     */
    private function migrateGroups(array $store, array $groups, string $time, bool $apply): int
    {
        $existing = $this->ledger->migrationRows($store, $groups, $apply);
        $changes = [];
        $count = 0;
        foreach ($groups as ['scope' => $scope, 'rows' => $rows]) {
            $new = $this->ledger->additions($rows, $existing[$this->ledger->scopeKey($scope)] ?? [], $scope);
            if ($new) {
                $changes[] = ['scope' => $scope, 'rows' => $new];
                $count += count($new);
            }
        }
        if ($apply && $changes) {
            $this->ledger->append($changes, $time);
            $this->campaigns->invalidateMany($store, $changes);
        }
        return $count;
    }

    /**
     * Attach the source record and exact SKU to a validation error.
     *
     * @param int $record
     * @param string $sku
     * @param LocalizedException $error
     * @return LocalizedException
     */
    private function recordError(int $record, string $sku, LocalizedException $error): LocalizedException
    {
        return new LocalizedException(__('CSV record %1. SKU "%2". %3', $record, $sku, $error->getMessage()), $error);
    }
}
