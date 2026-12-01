<?php

declare(strict_types=1);

namespace Hyrograsper\LunarFortis\Support;

use Illuminate\Contracts\Config\Repository;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\Order;
use RoundingMode;

/**
 * Converts between Lunar's amounts, scaled by the currency's decimal places,
 * and Fortis amounts, which are always in cents.
 */
final readonly class FortisAmounts
{
    private const int FORTIS_DECIMAL_PLACES = 2;

    public function __construct(private Repository $config) {}

    /**
     * The order's currency, when Fortis settles in it.
     */
    public function settlementCurrency(Order $order): ?Currency
    {
        $currency = $order->currency;

        if (! $currency instanceof Currency) {
            return null;
        }

        return $this->supports($currency) ? $currency : null;
    }

    public function supports(Currency $currency): bool
    {
        $currencies = $this->config->get('lunar-fortis.currencies') ?? ['USD'];

        if (! is_array($currencies)) {
            return false;
        }

        return in_array(mb_strtoupper($currency->code), array_map(strtoupper(...), array_filter($currencies, is_string(...))), true);
    }

    public function toFortis(int $value, Currency $currency): int
    {
        return $this->rescale($value, $this->decimalPlaces($currency), self::FORTIS_DECIMAL_PLACES);
    }

    public function fromFortis(int $cents, Currency $currency): int
    {
        return $this->rescale($cents, self::FORTIS_DECIMAL_PLACES, $this->decimalPlaces($currency));
    }

    private function decimalPlaces(Currency $currency): int
    {
        return max(0, $currency->decimal_places);
    }

    private function rescale(int $value, int $from, int $to): int
    {
        if ($from === $to) {
            return $value;
        }

        if ($to > $from) {
            return $value * 10 ** ($to - $from);
        }

        return (int) round($value / 10 ** ($from - $to), 0, RoundingMode::HalfAwayFromZero);
    }
}
