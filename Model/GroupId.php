<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model;

use Magento\Framework\Exception\LocalizedException;

class GroupId
{
    /** @var int */
    public readonly int $value;

    /**
     * Accept canonical group IDs only. A malformed group must never select the guest history.
     *
     * @param mixed $value
     */
    public function __construct(mixed $value)
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', (string)$value)
            || (int)$value > 4294967295 || (int)$value === 32000
        ) {
            throw new LocalizedException(__('Select an exact Magento customer group ID.'));
        }
        $this->value = (int)$value;
    }
}
