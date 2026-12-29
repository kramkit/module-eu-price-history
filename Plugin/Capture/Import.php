<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Plugin\Capture;

use KramKit\EuPriceHistory\Model\Capture\Coordinator;
use Magento\CatalogImportExport\Model\Import\Product;

class Import
{
    /**
     * Initialize the native services used by this component.
     *
     * @param Coordinator $capture
     */
    public function __construct(private readonly Coordinator $capture)
    {
    }

    /**
     * Fence all catalog changes performed by the import adapter.
     *
     * @param Product $subject
     * @param callable $proceed
     */
    public function aroundImportData(Product $subject, callable $proceed): mixed
    {
        return $this->capture->change($proceed, null, 'catalog_import');
    }
}
