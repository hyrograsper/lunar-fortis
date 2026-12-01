<?php

declare(strict_types=1);

return [

    /*
     * automatic: capture an Elements authorization before the order is placed.
     * manual: place the order on the authorization and capture it from the admin later.
     */
    'policy' => env('LUNAR_FORTIS_POLICY', 'automatic'),

    /*
     * Currencies Fortis settles in. An order in any other currency is refused.
     */
    'currencies' => ['USD'],

    'elements' => [
        /*
         * Accept an Elements payment only when its transaction_api_id was issued
         * to the cart being placed. Turn off only for a frontend that does not
         * issue ids through this package.
         */
        'require_transaction_binding' => env('LUNAR_FORTIS_REQUIRE_TRANSACTION_BINDING', true),
    ],

];
