@extends('layouts.admin-layout')

@section('title', 'Monetização do site')
@section('page-title', 'Monetização do site')

@section('content')
    <div class="space-y-5">
        <a href="{{ route('admin.monetization.payouts.index') }}" class="admin-btn admin-btn-secondary">Repasses pendentes</a>
        @include('admin.working-capital')

        <div class="admin-card">
            <div class="admin-card-body">
                <form method="GET" action="{{ route('admin.monetization') }}" class="flex flex-wrap items-end gap-3">
                    <label>
                        <span class="admin-label">Mês do pagamento (UTC)</span>
                        <input type="month" name="month" value="{{ $month }}" class="admin-input" required>
                    </label>
                    <label>
                        <span class="admin-label">Ambiente das gorjetas</span>
                        <select name="environment" class="admin-input">
                            <option value="live" @selected($environment === 'live')>Produção</option>
                            <option value="sandbox" @selected($environment === 'sandbox')>Sandbox</option>
                        </select>
                    </label>
                    <button type="submit" class="admin-btn admin-btn-primary">Consultar</button>
                </form>
                @if ($errors->any())
                    <p class="admin-alert admin-alert-danger mt-3">{{ $errors->first() }}</p>
                @endif
            </div>
        </div>

        <section class="admin-card" aria-labelledby="site-support-title">
            <div class="admin-card-body space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 id="site-support-title" class="text-lg font-bold">Apoio ao site</h2>
                    <div class="flex flex-wrap gap-2">
                        <a href="{{ route('admin.premium.index') }}#donation_goal_amount" class="admin-btn admin-btn-secondary">Configurar meta mensal</a>
                        <a href="{{ route('admin.premium.index') }}" class="admin-btn admin-btn-secondary">Configurações e conciliação do Premium</a>
                    </div>
                </div>
                <p class="text-sm opacity-75">Valores registrados antes das tarifas, excluindo pagamentos marcados como estornados e presentes revogados. O histórico de apoios não identifica o ambiente Stripe; o filtro de ambiente vale apenas para as gorjetas.</p>
                @php($labels = ['subscription' => 'Assinaturas Premium', 'donation' => 'Apoios avulsos', 'gift' => 'Presentes Premium'])
                @forelse ($support as $currency => $rows)
                    <div class="rounded-lg border border-zinc-300 p-3 dark:border-zinc-700">
                        <h3 class="font-semibold">{{ strtoupper($currency) }} {{ number_format($rows->sum('confirmed_cents') / 100, 2, ',', '.') }} em apoios registrados</h3>
                        <div class="mt-2 overflow-x-auto">
                            <table class="w-full text-left text-sm">
                                <caption class="sr-only">Apoios em {{ strtoupper($currency) }}</caption>
                                <thead class="border-b border-zinc-300 dark:border-zinc-700">
                                    <tr>
                                        <th scope="col" class="p-2">Origem</th>
                                        <th scope="col" class="p-2">Pagamentos válidos</th>
                                        <th scope="col" class="p-2">Estornados ou revogados</th>
                                        <th scope="col" class="p-2">Valor registrado</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-zinc-300 dark:divide-zinc-800">
                                    @foreach ($rows->sortBy('kind') as $row)
                                        <tr>
                                            <th scope="row" class="p-2 font-medium">{{ $labels[$row->kind] }}</th>
                                            <td class="p-2 tabular-nums">{{ number_format($row->payment_count - $row->reversed_count, 0, ',', '.') }}</td>
                                            <td class="p-2 tabular-nums">{{ number_format($row->reversed_count, 0, ',', '.') }}</td>
                                            <td class="whitespace-nowrap p-2 tabular-nums">{{ strtoupper($currency) }} {{ number_format($row->confirmed_cents / 100, 2, ',', '.') }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @empty
                    <p class="text-sm">Nenhum pagamento de apoio registrado neste mês.</p>
                @endforelse
            </div>
        </section>

        <section class="admin-card" aria-labelledby="creator-tips-title">
            <div class="admin-card-body space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 id="creator-tips-title" class="text-lg font-bold">Gorjetas a criadores · {{ $environment === 'live' ? 'Produção' : 'Sandbox' }}</h2>
                    <a href="{{ route('admin.creator-tips.report', compact('month', 'environment')) }}" class="admin-btn admin-btn-secondary">Ver relatório detalhado de gorjetas</a>
                </div>
                <div class="rounded-lg border border-zinc-300 p-3 dark:border-zinc-700">
                    <p class="text-sm">Comissão do site após devoluções</p>
                    <p class="text-xl font-bold tabular-nums">{{ $retainedCommission === null ? '—' : 'R$ '.number_format($retainedCommission / 100, 2, ',', '.') }}</p>
                    <p class="mt-1 text-sm opacity-75">O valor bruto das gorjetas é cobrado na conta Stripe do criador. Só a comissão pertence ao site.</p>
                </div>
                @include('tips.report-summary')
            </div>
        </section>
    </div>
@endsection
