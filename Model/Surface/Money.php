<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Surface;

class Money
{
    /**
     * Compare a live platform amount with the decimal approved payable price.
     *
     * @param mixed $amount
     * @param string $approved
     * @return bool
     */
    public function matches(mixed $amount, string $approved): bool
    {
        if ((!is_int($amount) && !is_float($amount) && !is_string($amount))
            || !is_numeric($amount)
            || !is_finite((float)$amount)
            || !preg_match('/\A[0-9]{1,16}(?:\.[0-9]{1,4})?\z/', $approved)
        ) {
            return false;
        }
        if (is_string($amount) && preg_match('/\A[0-9]{1,16}(?:\.[0-9]+)?\z/', $amount)) {
            return bccomp($amount, $approved, max(4, strlen(explode('.', $amount, 2)[1] ?? ''))) === 0;
        }
        return abs((float)$amount - (float)$approved) < 0.0000001;
    }
}
