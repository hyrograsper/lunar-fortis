<?php

declare(strict_types=1);

namespace Hyrograsper\LunarFortis\Actions\Payments;

use Hyrograsper\LunarFortis\Models\FortisPaymentIntent;
use Lunar\Core\Models\Cart;

/**
 * Issues a transaction_api_id for one Elements payment on a cart. Placement
 * accepts a Fortis transaction only when it carries an id issued this way.
 */
final readonly class IssueTransactionApiId
{
    public function handle(Cart $cart): string
    {
        $transactionApiId = 'lf-'.bin2hex(random_bytes(16));

        FortisPaymentIntent::query()->create([
            'cart_id' => $cart->id,
            'transaction_api_id' => $transactionApiId,
        ]);

        return $transactionApiId;
    }
}
