<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;

class DisabledPaymentGateway implements PaymentGateway
{
    public function driver(): string
    {
        return 'disabled';
    }

    public function adapterName(): string
    {
        return 'Disabled Gateway';
    }

    public function isAvailable(): bool
    {
        return false;
    }

    public function supportedMethods(): array
    {
        return [];
    }

    public function initiate(object $order, string $method, ?string $idempotencyKey = null): array
    {
        abort(503, 'Les commandes sont temporairement indisponibles : le paiement réel est en cours de configuration.');
    }

    public function confirm(object $order, array $payload = []): array
    {
        abort(503, 'Le paiement réel est en cours de configuration.');
    }

    public function refund(string $paymentReference, int $amountCentimes, string $reason): array
    {
        abort(503, 'Le remboursement réel est en cours de configuration.');
    }
}
