<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;

class SendSimulatorWebhook implements ShouldQueue
{
    use Queueable;

    /** @param array<string,mixed> $payload */
    public function __construct(public string $source, public array $payload) {}

    public function handle(): void
    {
        $secret = (string) config('services.souqhub.'.$this->source.'_secret');
        if ($secret === '') {
            throw new \RuntimeException('Simulator webhook secret is not configured.');
        }
        $body = json_encode($this->payload, JSON_THROW_ON_ERROR);
        Http::withHeaders(['X-SouqHub-Signature' => hash_hmac('sha256', $body, $secret)])->withBody($body, 'application/json')->timeout(15)->post(rtrim((string) config('app.url'), '/').'/api/v1/webhooks/'.$this->source)->throw();
    }
}
