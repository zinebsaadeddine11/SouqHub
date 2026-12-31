<?php

namespace App\Providers;

use App\Contracts\PaymentGateway;
use App\Services\Payments\PaymentGatewayManager;
use Illuminate\Support\ServiceProvider;
use Meilisearch\Client as MeilisearchClient;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PaymentGateway::class, function ($app): PaymentGateway {
            return $app->make(PaymentGatewayManager::class)->resolve();
        });

        $this->app->singleton(MeilisearchClient::class, function (): MeilisearchClient {
            return new MeilisearchClient(
                (string) config('scout.meilisearch.host'),
                config('scout.meilisearch.key')
            );
        });
    }

    public function boot(): void
    {
        //
    }
}
