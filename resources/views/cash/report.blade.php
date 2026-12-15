@extends('layouts.admin-layout')
@section('title', 'Operações da carteira '.config('cash.name'))
@section('page-title', 'Operações da carteira '.config('cash.name'))
@section('content')
    @php($format = \App\Services\CashWallet::format(...))
    <div class="space-y-5">
        <div class="admin-card">
            <div class="admin-card-body space-y-3">
                <div class="flex flex-wrap gap-2">
                    <a class="admin-btn admin-btn-secondary" href="{{ route('admin.cash.settings') }}">Taxas da carteira</a>
                    <a class="admin-btn admin-btn-secondary" href="{{ route('admin.bounties.index') }}">Bounties</a>
                    <a class="admin-btn admin-btn-secondary" href="{{ route('admin.monetization.payouts.index') }}">Repasses pendentes</a>
                </div>
                <p class="text-sm opacity-75">Os saldos abaixo refletem o registro interno da conta selecionada. Eles não representam o saldo bancário nem somam contas ou ambientes diferentes.</p>
                @if ($errors->any())
                    <p role="alert">{{ $errors->first() }}</p>
                @endif
                @if (session('success'))
                    <p role="status">{{ session('success') }}</p>
                @endif
                @if ($accounts->isNotEmpty())
                    <form method="GET" action="{{ route('admin.cash.report') }}" class="flex flex-wrap items-end gap-3">
                        <label>Conta do provedor
                            <select name="account" class="admin-input block">
                                @foreach ($accounts as $identifier)
                                    <option value="{{ $identifier }}" @selected($identifier === $account)>{{ $identifier }}{{ $identifier === $active ? ' (padrão)' : '' }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Tipo
                            <select name="kind" class="admin-input block">
                                <option value="">Todos</option>
                                @foreach ($categories as $key => $label)
                                    <option value="{{ $key }}" @selected(($filters['kind'] ?? null) === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Situação
                            <select name="status" class="admin-input block">
                                <option value="">Todas</option>
                                @foreach ($states as $key => $label)
                                    <option value="{{ $key }}" @selected(($filters['status'] ?? null) === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <button class="admin-btn admin-btn-primary">Filtrar operações</button>
                    </form>
                    @if (in_array($account, $enabledAccounts, true) && $pendingWithdrawals > 0)
                        <form method="POST" action="{{ route('admin.cash.reconcile-withdrawals') }}">
                            @csrf
                            <input type="hidden" name="account" value="{{ $account }}">
                            <button class="admin-btn admin-btn-secondary">Conciliar saques pendentes agora</button>
                        </form>
                    @endif
                @endif
            </div>
        </div>

        <section class="admin-card" aria-labelledby="cash-balances">
            <div class="admin-card-body space-y-3">
                <h2 id="cash-balances" class="text-xl font-bold">Saldos da carteira</h2>
                <dl class="grid grid-cols-2 gap-3 md:grid-cols-4">
                    @foreach (['purchased' => 'Comprado', 'reserved' => 'Reservado em bounties', 'earned' => 'Ganho disponível', 'withdrawing' => 'Reservado para saque', 'reversal_debt' => 'Pendência de recargas'] as $field => $label)
                        <div><dt class="text-sm opacity-75">{{ $label }}</dt><dd class="font-semibold tabular-nums">{{ $format((int) $balances->$field) }} {{ config('cash.name') }}</dd></div>
                    @endforeach
                    <div><dt class="text-sm opacity-75">Contas com pendência</dt><dd class="font-semibold tabular-nums">{{ $balances->debt_accounts }}</dd></div>
                    <div><dt class="text-sm opacity-75">Saques pendentes</dt><dd class="font-semibold tabular-nums">{{ $pendingWithdrawals }}</dd></div>
                </dl>
            </div>
        </section>

        <section class="admin-card" aria-labelledby="cash-schedule">
            <div class="admin-card-body space-y-3">
                <h2 id="cash-schedule" class="text-xl font-bold">Rotinas agendadas</h2>
                <p class="text-sm opacity-75">Mostra somente execuções feitas pelo agendador. Um comando pode concluir sem movimentar saldo ou sem um provedor disponível.</p>
                <dl class="grid gap-3 sm:grid-cols-2">
                    @foreach ($schedule as $task)
                        <div class="rounded border border-zinc-300 p-3 dark:border-zinc-700">
                            <dt class="font-semibold">{{ $task['label'] }}</dt>
                            <dd>{{ $task['status'] }}</dd>
                            <dd class="text-sm opacity-75">
                                A cada {{ $task['interval'] }} min
                                @if ($task['finished_at']) · Última execução: {{ $task['finished_at'] }} UTC @endif
                            </dd>
                        </div>
                    @endforeach
                </dl>
            </div>
        </section>

        <section class="admin-card" aria-labelledby="cash-operations">
            <div class="admin-card-body space-y-3">
                <h2 id="cash-operations" class="text-xl font-bold">Operações da conta</h2>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-zinc-300 dark:border-zinc-700">
                            <tr>
                                <th scope="col" class="p-2">Data</th>
                                <th scope="col" class="p-2">Conta do usuário</th>
                                <th scope="col" class="p-2">Tipo</th>
                                <th scope="col" class="p-2">Situação</th>
                                <th scope="col" class="p-2">Valor na carteira</th>
                                <th scope="col" class="p-2">Valores em BRL</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-300 dark:divide-zinc-700">
                            @forelse ($operations as $operation)
                                <tr>
                                    <td class="whitespace-nowrap p-2">{{ $operation->created_at }}</td>
                                    <td class="p-2">{{ $operation->user_name ?? 'Conta removida' }}</td>
                                    <td class="p-2">
                                        {{ $categories[$operation->kind] }}
                                        @if ($operation->translation_bounty_id)
                                            <a class="block underline" href="{{ route('bounties.show', $operation->translation_bounty_id) }}">Bounty #{{ $operation->translation_bounty_id }}</a>
                                        @endif
                                    </td>
                                    <td class="p-2">{{ $states[$operation->status] }}</td>
                                    <td class="whitespace-nowrap p-2 tabular-nums">{{ $format($operation->units) }} {{ config('cash.name') }}</td>
                                    <td class="whitespace-nowrap p-2 tabular-nums">
                                        @if ($operation->kind === 'topup_reversal')
                                            Revertido: R$ {{ $format($operation->reversed_cents) }}
                                        @elseif ($operation->quote)
                                            <p>Bruto: R$ {{ $format($operation->quote['gross']) }} · Líquido: R$ {{ $format($operation->quote['net']) }}</p>
                                            <p>Tarifa do provedor: R$ {{ $format($operation->quote['provider_fee']) }} · Site: R$ {{ $format($operation->quote['site_fee']) }}</p>
                                        @else
                                            —
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="p-2">Nenhuma operação encontrada.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $operations->links() }}
            </div>
        </section>
    </div>
@endsection
