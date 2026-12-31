<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;

class PaymentGatewayManager
{
    public function __construct(
        private SandboxPaymentGateway $sandbox,
        private DisabledPaymentGateway $disabled,
    ) {}

    public function resolve(): PaymentGateway
    {
        if (app()->environment('production')) {
            return $this->disabled;
        }

        if (config('payments.driver') === 'sandbox') {
            return $this->sandbox;
        }

        return $this->disabled;
    }
}
