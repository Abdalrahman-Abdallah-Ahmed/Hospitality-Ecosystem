<?php

namespace App\Http\Controllers\Core;

use App\Http\Controllers\Controller;
use App\Support\Money\Currencies;
use Illuminate\Http\JsonResponse;

/**
 * The currency codes there are, for a picker (spec 052). The same for every
 * hotel, so it needs only the API key.
 */
class CurrencyController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return apiResponse(__('Currencies fetched successfully.'), 200, Currencies::codes());
    }
}
