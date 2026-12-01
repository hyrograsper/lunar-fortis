<?php

declare(strict_types=1);

namespace Hyrograsper\LunarFortis\Support;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use LogicException;
use Lunar\Core\Models\Cart;

/**
 * One payment placement per cart at a time. The lock outlives the slowest
 * placement the Fortis HTTP settings allow, so it cannot expire while a
 * placement is still waiting on Fortis.
 */
final readonly class PaymentLock
{
    private const int FORTIS_CALLS = 4;

    private const int MARGIN_SECONDS = 30;

    public function __construct(private Cache $cache, private Config $config) {}

    public function forCart(Cart $cart): Lock
    {
        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            throw new LogicException('Lunar Fortis needs a cache store that supports locks.');
        }

        return $store->lock("lunar-fortis:cart:{$cart->id}", $this->seconds());
    }

    public function seconds(): int
    {
        $attempts = max(1, $this->integer('fortis.retry.attempts', 3));
        $timeout = max(1, $this->integer('fortis.timeout', 30));
        $delay = filter_var($this->config->get('fortis.retry.exponential_backoff', false), FILTER_VALIDATE_BOOLEAN)
            ? $this->integer('fortis.retry.max_delay', 10000)
            : $this->integer('fortis.retry.delay', 1000);

        $perCall = $attempts * $timeout + (int) ceil(($attempts - 1) * max(0, $delay) / 1000);

        return self::FORTIS_CALLS * $perCall + self::MARGIN_SECONDS;
    }

    private function integer(string $key, int $default): int
    {
        $value = $this->config->get($key, $default);

        return is_numeric($value) ? (int) $value : $default;
    }
}
