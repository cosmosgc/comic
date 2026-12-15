<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

class CashSchedule
{
    private const TASKS = [
        'bounties:expire' => ['label' => 'Expiração dos bounties', 'interval' => 60],
        'cash:reconcile-withdrawals' => ['label' => 'Conciliação dos saques', 'interval' => 5],
    ];

    public static function record(string $command, bool $successful): void
    {
        Cache::put('cash:schedule:'.$command, [
            'finished_at' => now('UTC')->toDateTimeString(),
            'successful' => $successful,
        ], now()->addDays(7));
    }

    /** @return array<string, array{label: string, interval: int, status: string, finished_at: ?string}> */
    public static function statuses(): array
    {
        $statuses = [];
        foreach (self::TASKS as $command => $task) {
            $run = Cache::get('cash:schedule:'.$command);
            $finished = $run['finished_at'] ?? null;
            $statuses[$command] = $task + [
                'finished_at' => $finished,
                'status' => match (true) {
                    $finished === null => 'Sem execução registrada',
                    ! $run['successful'] => 'Última execução falhou',
                    $finished < now('UTC')->subMinutes($task['interval'] * 2)->toDateTimeString() => 'Sem execução recente',
                    default => 'Execução concluída',
                },
            ];
        }

        return $statuses;
    }
}
