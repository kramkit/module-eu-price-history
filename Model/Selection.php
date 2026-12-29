<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model;

use Magento\Framework\Exception\LocalizedException;

/** One canonical bundle identity, shared with the cart and the price history. */
class Selection
{
    /**
     * Convert the canonical bundle selection into Magento buy request fields.
     *
     * @param string $value Sorted option, selection and quantity identifiers.
     * @return array
     */
    public function options(string $value): array
    {
        if ($value === '') {
            return [];
        }
        if (strlen($value) > 512) {
            throw new LocalizedException(__('The bundle selection is too long.'));
        }
        $items = [];
        $quantities = [];
        $last = [0, 0];
        $seen = [];
        foreach (explode(',', $value) as $pair) {
            if (!preg_match('/\A([1-9]\d{0,8})=([1-9]\d{0,8})\*([1-9]\d{0,4})\z/', $pair, $parts)) {
                throw new LocalizedException(__('Use option=selection*quantity for each bundle component.'));
            }
            [, $option, $selection, $qty] = array_map('intval', $parts);
            if (isset($seen[$selection]) || [$option, $selection] <= $last
                || ($quantities[$option] ?? $qty) !== $qty
            ) {
                throw new LocalizedException(
                    __('Sort unique components by option and selection with one quantity per option.')
                );
            }
            $items[$option][] = $selection;
            $seen[$selection] = true;
            $quantities[$option] = $qty;
            $last = [$option, $selection];
        }
        return ['bundle_option' => $items, 'bundle_option_qty' => $quantities];
    }
}
