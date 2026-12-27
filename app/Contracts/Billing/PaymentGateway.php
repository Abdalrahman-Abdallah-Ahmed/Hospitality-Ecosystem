<?php

namespace App\Contracts\Billing;

use App\Exceptions\Billing\GatewayUnavailable;
use App\Exceptions\Billing\InvalidGatewaySignature;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Services\Billing\Gateway\CheckoutSession;
use App\Services\Billing\Gateway\GatewayEventData;
use Illuminate\Http\Request;

/**
 * A payment provider, behind a contract that names no provider (spec 036, D26).
 * Provider-specific fields never leave a driver, and a driver never writes to
 * the database: attempts, events and payments are recorded by the platform.
 *
 * The owner pays every order on the provider's checkout page. The platform
 * never charges on its own and keeps no card or provider token: a driver must
 * not ask the provider to save the payer's card.
 *
 * Amounts are integer minor units in the order's currency. Network and
 * provider errors throw GatewayUnavailable; a driver with no provider throws
 * OnlinePaymentUnavailable. See specs/036-payment-gateway-suspension/contracts/gateway-contract.md.
 */
interface PaymentGateway
{
    public function name(): string;

    /** Whether online payment is possible at all: false for the `none` driver. */
    public function available(): bool;

    public function supportsCurrency(string $currency): bool;

    /** A page where the owner pays this order. The order and attempt ids go to the provider as references; `$language` (`en`, `ar`) is the page's. */
    public function checkout(Order $order, PaymentAttempt $attempt, string $returnUrl, string $language): CheckoutSession;

    /**
     * Verify the signature first, then normalize the event.
     *
     * @throws InvalidGatewaySignature
     */
    public function parseWebhook(Request $request): GatewayEventData;

    /**
     * Ask the provider for the attempt's result (spec 038, FR-009). Returns
     * the same event, with the same providerEventId, that its webhook would
     * give, so the two routes are stored and applied once. Null while there
     * is no final result, or when the provider does not know the session.
     *
     * @throws GatewayUnavailable
     */
    public function fetchResult(PaymentAttempt $attempt): ?GatewayEventData;

    public function receiptUrl(Payment $payment): ?string;
}
