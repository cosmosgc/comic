<?php

use App\Services\BountyExpiration;
use App\Services\CashWallet;
use App\Support\CashSchedule;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// Weekly forum digest for members who opted in (profile → Editar perfil).
Schedule::command('forum:digest')->weeklyOn(1, '08:00');

// Hide/expire marketplace listings past their reference date and ping sellers.
Schedule::command('marketplace:expire')->dailyAt('00:15');

Artisan::command('bounties:expire', function (BountyExpiration $bounties) {
    $this->info($bounties->expire().' pedido(s) expirado(s).');
})->purpose('Encerra bounties vencidos elegíveis para devolução');

Schedule::command('bounties:expire')->hourly()->withoutOverlapping()
    ->onSuccess(fn () => CashSchedule::record('bounties:expire', true))
    ->onFailure(fn () => CashSchedule::record('bounties:expire', false));

Artisan::command('cash:reconcile-withdrawals', function (CashWallet $cash) {
    $this->info($cash->reconcilePendingWithdrawals().' saque(s) com resultado definitivo registrado.');
})->purpose('Confirma saques pendentes ou libera as reservas de saques que falharam definitivamente');

Schedule::command('cash:reconcile-withdrawals')->everyFiveMinutes()->withoutOverlapping()
    ->onSuccess(fn () => CashSchedule::record('cash:reconcile-withdrawals', true))
    ->onFailure(fn () => CashSchedule::record('cash:reconcile-withdrawals', false));
