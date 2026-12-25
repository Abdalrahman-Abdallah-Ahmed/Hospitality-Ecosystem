<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Platform features (specs/019-transactions-feature-flag)
    |--------------------------------------------------------------------------
    |
    | Platform-wide switches, read by the `feature:{name}` route middleware.
    | They are changed only by environment and deploy: no endpoint, hotel
    | setting or role can turn one on.
    |
    */

    // Sales (spec 049, D11). Off until the owner decides to offer it: the
    // /sales endpoints answer 404 and no payment is shown anywhere.
    'sales' => (bool) env('FEATURE_SALES', false),

];
