<?php

namespace App\Contracts;

interface PaymentGateway
{
    public function driver(): string;

    public function adapterName(): string;

    public function isAvailable(): bool;

    /** @return list<string> */
    public function supportedMethods(): array;

    /** @return array<string,mixed> */
    public function initiate(object $order, string $method, ?string $idempotencyKey = null): array;

    /** @param array<string,mixed> $payload
     *  @return array<string,mixed>
     */
    public function confirm(object $order, array $payload = []): array;

    /** @return array<string,mixed> */
    public function refund(string $paymentReference, int $amountCentimes, string $reason): array;
}
