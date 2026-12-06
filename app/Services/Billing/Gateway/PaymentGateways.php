<?php

namespace App\Services\Billing\Gateway;

use App\Services\Billing\Gateway\Drivers\FakeGateway;
use App\Services\Billing\Gateway\Drivers\KashierGateway;
use App\Services\Billing\Gateway\Drivers\NullGateway;
use Illuminate\Support\Manager;
use RuntimeException;

/**
 * Picks the payment provider from config('billing.gateway.driver') (spec 036,
 * R1). A real provider gets a create<Name>Driver() and a config entry, and
 * must pass PaymentGatewayContractTest.
 */
class PaymentGateways extends Manager
{
    public function getDefaultDriver(): string
    {
        return (string) ($this->config->get('billing.gateway.driver') ?: 'none');
    }

    public function createNoneDriver(): NullGateway
    {
        return new NullGateway;
    }

    public function createFakeDriver(): FakeGateway
    {
        if ($this->container->environment('production')) {
            throw new RuntimeException('The fake payment gateway cannot run in production.');
        }

        return new FakeGateway;
    }

    /** Kashier payment sessions (spec 038). */
    public function createKashierDriver(): KashierGateway
    {
        return new KashierGateway;
    }
}
