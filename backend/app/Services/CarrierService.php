<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CarrierService
{
    public function __construct(private PaymentService $payments) {}

    public function applyUpdate(string $eventId, int $subOrderId, string $status): string
    {
        return DB::transaction(function () use ($eventId, $subOrderId, $status): string {
            $inserted = DB::table('webhook_events')->insertOrIgnore([
                'event_id' => $eventId,
                'source' => 'carrier',
                'payload' => json_encode(['event_id' => $eventId, 'sub_order_id' => $subOrderId, 'status' => $status], JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if (! $inserted) {
                return 'duplicate';
            }

            $sub = DB::table('sub_orders')->where('id', $subOrderId)->lockForUpdate()->first();
            if (! $sub || ($status === 'shipped' && $sub->status !== 'preparing') || ($status === 'delivered' && $sub->status !== 'shipped')) {
                throw ValidationException::withMessages(['status' => 'Invalid carrier status transition.']);
            }

            $update = ['status' => $status, 'updated_at' => now()];
            if ($status === 'shipped') {
                $update['carrier_name'] = $sub->carrier_name ?: 'SouqExpress Sandbox';
                $update['carrier_tracking_code'] = $sub->carrier_tracking_code ?: ('TRK-'.$sub->id.'-'.strtoupper(Str::random(6)));
            }
            if ($status === 'delivered') {
                $update['delivered_at'] = now();
            }

            DB::table('sub_orders')->where('id', $sub->id)->update($update);

            if ($status === 'delivered' && $sub->payment_method === 'cod') {
                $this->payments->captureCodForSubOrder($sub->id);
            }

            return 'updated';
        }, 3);
    }
}
