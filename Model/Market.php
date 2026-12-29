<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model;

use Magento\Framework\Data\OptionSourceInterface;

class Market implements OptionSourceInterface
{
    /**
     * Provide the supported markets and the analysis-only mode for store configuration.
     *
     * @return array[]
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => '', 'label' => __('Analysis only')],
            ['value' => 'DE', 'label' => __('Germany')],
            ['value' => 'PL', 'label' => __('Poland')],
            ['value' => 'FR', 'label' => __('Metropolitan France')],
        ];
    }
}
