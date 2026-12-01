<?php

declare(strict_types=1);

namespace Hyrograsper\LunarFortis\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A transaction_api_id issued to a cart for one Elements payment, and the
 * Fortis transaction and Lunar order it ended up with.
 *
 * @property int $id
 * @property int $cart_id
 * @property string $transaction_api_id
 * @property ?string $transaction_id
 * @property ?int $order_id
 */
final class FortisPaymentIntent extends Model
{
    protected $table = 'lunar_fortis_payment_intents';

    protected $guarded = [];

    protected $casts = [
        'cart_id' => 'integer',
        'order_id' => 'integer',
    ];
}
