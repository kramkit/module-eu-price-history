<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Framework\Exception\LocalizedException;

/** Canonical UTC timestamps and four-place money for the evidence ledger. */
class Input
{
    private const UTC_FORMAT = 'Y-m-d\TH:i:s\Z';

    /**
     * Convert strict UTC input to a sortable database timestamp.
     *
     * @param string $value
     * @return string
     */
    public function time(string $value): string
    {
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $value)) {
            throw new LocalizedException(__('Use UTC format YYYY-MM-DDTHH:MM:SSZ.'));
        }
        $date = DateTimeImmutable::createFromFormat('!' . self::UTC_FORMAT, $value, new DateTimeZone('UTC'));
        if (!$date || $date->format(self::UTC_FORMAT) !== $value || $value < '1001-01-01T00:00:00Z') {
            throw new LocalizedException(__('Use a valid UTC timestamp such as 2026-11-27T09:00:00Z.'));
        }
        return $date->format('Y-m-d H:i:s');
    }

    /**
     * Normalize a gross unit price without floating point conversion.
     *
     * @param string $value
     * @return string
     */
    public function price(string $value): string
    {
        if (!preg_match('/\A[0-9]{1,16}(?:\.[0-9]{1,4})?\z/', $value)) {
            throw new LocalizedException(__('Enter a non-negative unit price with up to four decimal places.'));
        }
        return bcadd($value, '0', 4);
    }

    /**
     * Validate an optional advertised percentage in hundredths.
     *
     * @param string|null $value
     * @return string|null
     */
    public function claim(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!preg_match('/\A[0-9]{1,3}(?:\.[0-9]{1,2})?\z/', $value)
            || bccomp($value, '0', 2) <= 0 || bccomp($value, '100', 2) > 0
        ) {
            throw new LocalizedException(__('Enter a discount percentage from 0.01 to 100.'));
        }
        return bcadd($value, '0', 2);
    }
}
