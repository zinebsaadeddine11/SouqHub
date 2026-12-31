<?php

use App\Services\EscrowService;
use App\Services\StockReservationService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('souqhub:release-expired-reservations', function (StockReservationService $stock): void {
    $this->info('Released '.$stock->releaseExpired().' reservations.');
});
Artisan::command('souqhub:release-escrow', function (EscrowService $escrow): void {
    $count = 0;
    foreach (DB::table('sub_orders')->where('status', 'delivered')->whereNull('released_at')->pluck('id') as $id) {
        $count += (int) $escrow->release($id);
    }
    $this->info("Released $count sub-orders.");
});
Artisan::command('souqhub:simulate-escrow-release', function (EscrowService $escrow): void {
    if (app()->environment('production')) {
        $this->error('Simulation is disabled in production.');

        return;
    }
    $count = 0;
    foreach (DB::table('sub_orders')->where('status', 'delivered')->whereNull('released_at')->pluck('id') as $id) {
        $count += (int) $escrow->release($id, true);
    }
    $this->info("Released $count eligible sub-orders.");
});
Schedule::command('souqhub:release-expired-reservations')->everyMinute()->withoutOverlapping();
Schedule::command('souqhub:release-escrow')->everyMinute()->withoutOverlapping();

Artisan::command('souqhub:grant-local-role {email} {role}', function (string $email, string $role): void {
    if (! app()->environment('local', 'testing')) {
        $this->error('This command is available only in local development.');

        return;
    }
    if (! in_array($role, ['buyer', 'seller', 'moderator', 'finance', 'admin'], true)) {
        $this->error('Invalid role.');

        return;
    }
    $user = DB::table('users')->where('email', $email)->whereNotNull('google_sub')->first();
    if (! $user) {
        $this->error('Sign in with Google first; no matching Google account exists.');

        return;
    }
    DB::table('users')->where('id', $user->id)->update(['role' => $role, 'updated_at' => now()]);
    $this->info('Local role updated. Sign out and sign in again.');
});
