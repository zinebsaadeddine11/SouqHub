<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGateway;
use App\Services\PaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SandboxPaymentGateway implements PaymentGateway
{
    public function __construct(private PaymentService $paymentService) {}

    public function driver(): string
    {
        return 'sandbox';
    }

    public function adapterName(): string
    {
        return 'CMI / Payzone Sandbox Adapter';
    }

    public function isAvailable(): bool
    {
        return ! app()->environment('production') && config('payments.driver') === 'sandbox';
    }

    public function supportedMethods(): array
    {
        return ['sandbox_card', 'cod'];
    }

    public function initiate(object $order, string $method, ?string $idempotencyKey = null): array
    {
        abort_unless($this->isAvailable(), 503, 'Sandbox payment driver is disabled.');
        if (! in_array($method, $this->supportedMethods(), true)) {
            throw ValidationException::withMessages(['payment_method' => 'Mode de paiement non supporté en Sandbox.']);
        }
        $prefix = $method === 'cod' ? 'SBX-COD' : 'SBX-CMI';
        $reference = $order->payment_reference ?: ($prefix.'-'.$order->id.'-'.strtoupper(Str::random(8)));
        $status = $method === 'cod' ? 'cod_pending_delivery' : 'requires_3ds';

        DB::table('orders')->where('id', $order->id)->update([
            'payment_driver' => $this->driver(),
            'payment_method' => $method,
            'payment_reference' => $reference,
            'payment_status' => $status,
            'updated_at' => now(),
        ]);

        return [
            'driver' => $this->driver(),
            'adapter' => $this->adapterName(),
            'method' => $method,
            'reference' => $reference,
            'status' => $status,
            'requires_3ds' => $method === 'sandbox_card',
        ];
    }

    public function confirm(object $order, array $payload = []): array
    {
        abort_unless($this->isAvailable(), 503, 'Sandbox payment driver is disabled.');
        $outcome = $payload['outcome'] ?? 'authorized';
        if (! in_array($outcome, ['authorized', 'failed'], true)) {
            throw ValidationException::withMessages(['outcome' => 'Résultat 3-D Secure invalide.']);
        }

        if ($order->payment_method === 'cod') {
            return [
                'status' => $order->payment_status,
                'order_id' => (int) $order->id,
                'reference' => $order->payment_reference,
                'adapter' => $this->adapterName(),
            ];
        }

        if ($outcome === 'failed') {
            DB::transaction(function () use ($order): void {
                $lockedOrder = DB::table('orders')->where('id', $order->id)->lockForUpdate()->first();
                if (! $lockedOrder || $lockedOrder->payment_status === 'captured') {
                    throw ValidationException::withMessages(['order' => 'Cette commande est déjà encaissée.']);
                }
                if ($lockedOrder->payment_status === 'failed') {
                    return;
                }
                $reservations = DB::table('reservations')->where('order_id', $order->id)->where('status', 'active')->orderBy('variant_id')->lockForUpdate()->get();
                foreach ($reservations as $reservation) {
                    DB::table('variants')->where('id', $reservation->variant_id)->where('stock_reserved', '>=', $reservation->quantity)->decrement('stock_reserved', $reservation->quantity);
                    DB::table('reservations')->where('id', $reservation->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
                }
                DB::table('sub_orders')->where('order_id', $order->id)->where('status', 'pending_payment')->update(['status' => 'cancelled', 'updated_at' => now()]);
                DB::table('orders')->where('id', $order->id)->update(['payment_status' => 'failed', 'updated_at' => now()]);
            }, 3);

            return [
                'status' => 'failed',
                'order_id' => (int) $order->id,
                'reference' => $order->payment_reference,
                'adapter' => $this->adapterName(),
            ];
        }

        DB::table('orders')->where('id', $order->id)->whereNull('payment_started_at')->update([
            'payment_started_at' => now(),
            'updated_at' => now(),
        ]);

        $captureStatus = $this->paymentService->capture([
            'event_id' => 'sandbox-pay-'.$order->id,
            'order_id' => (int) $order->id,
            'amount_centimes' => (int) $order->total_centimes,
        ]);

        if (in_array($captureStatus, ['captured', 'duplicate', 'already_processed'], true)) {
            DB::table('orders')->where('id', $order->id)->update(['payment_status' => 'captured', 'updated_at' => now()]);
        } elseif ($captureStatus === 'refunded') {
            DB::table('orders')->where('id', $order->id)->update(['payment_status' => 'refunded', 'updated_at' => now()]);
        }

        return [
            'status' => $captureStatus === 'refunded' ? 'refunded' : 'captured',
            'capture_result' => $captureStatus,
            'order_id' => (int) $order->id,
            'reference' => $order->payment_reference,
            'adapter' => $this->adapterName(),
        ];
    }

    public function refund(string $paymentReference, int $amountCentimes, string $reason): array
    {
        abort_unless($this->isAvailable(), 503, 'Sandbox payment driver is disabled.');

        return [
            'driver' => $this->driver(),
            'adapter' => $this->adapterName(),
            'refund_reference' => 'SBX-REF-'.strtoupper(Str::random(10)),
            'payment_reference' => $paymentReference,
            'amount_centimes' => $amountCentimes,
            'reason' => $reason,
            'status' => 'refunded',
        ];
    }
}
