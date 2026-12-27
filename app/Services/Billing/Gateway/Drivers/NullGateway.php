<?php

namespace App\Services\Billing\Gateway\Drivers;

use App\Contracts\Billing\PaymentGateway;
use App\Exceptions\Billing\OnlinePaymentUnavailable;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Services\Billing\Gateway\CheckoutSession;
use App\Services\Billing\Gateway\GatewayEventData;
use Illuminate\Http\Request;

/**
 * The MVP default (D26): no provider is bound, so every online payment answers
 * "not available" and orders are paid by hand by a super admin.
 */
class NullGateway implements PaymentGateway
{
    public function name(): string
    {
        return 'none';
    }

    public function available(): bool
    {
        return false;
    }

    public function supportsCurrency(string $currency): bool
    {
        return false;
    }

    public function checkout(Order $order, PaymentAttempt $attempt, string $returnUrl, string $language): CheckoutSession
    {
        throw new OnlinePaymentUnavailable;
    }

    public function parseWebhook(Request $request): GatewayEventData
    {
        throw new OnlinePaymentUnavailable;
    }

    public function fetchResult(PaymentAttempt $attempt): ?GatewayEventData
    {
        throw new OnlinePaymentUnavailable;
    }

    public function receiptUrl(Payment $payment): ?string
    {
        return null;
    }
}
