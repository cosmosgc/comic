@extends('layouts.app')
@section('title', 'Carteira '.config('cash.name'))
@section('content')
    @php($currencyName = config('cash.name'))
    <div class="mx-auto max-w-4xl space-y-5">
        <h1 class="text-3xl font-bold">Carteira {{ $currencyName }}</h1>
        @include('profile.dashboard-tabs')
        <p>Use o saldo comprado para financiar traduções. Só o saldo ganho em bounties aprovados pode ser sacado.</p>
        @if (session('success')) <p role="status">{{ session('success') }}</p> @endif
        @if ($errors->any()) <p role="alert" class="text-rose-300">{{ $errors->first() }}</p> @endif
        @php($format = \App\Services\CashWallet::format(...))
        @forelse ($wallets as $wallet)
            <section class="rounded-xl border border-zinc-800 p-4">
                <h2 class="font-semibold">Saldo: {{ $wallet->gateway }}</h2>
                <dl class="mt-2 grid grid-cols-2 gap-3 sm:grid-cols-4">
                    @foreach (['purchased' => 'Comprado', 'reserved' => 'Reservado em bounties', 'earned' => 'Ganho disponível', 'withdrawing' => 'Saque pendente'] as $field => $label)
                        <div><dt class="text-sm text-zinc-400">{{ $label }}</dt><dd>{{ $format($wallet->$field) }} {{ $currencyName }}</dd></div>
                    @endforeach
                </dl>
                @if ($wallet->reversal_debt > 0)
                    <p class="mt-3 text-sm text-amber-300">Pendência de recarga: {{ $format($wallet->reversal_debt) }} {{ $currencyName }}. Novos aportes e saques ficam bloqueados até a regularização. Créditos e reservas devolvidas abatem a pendência primeiro.</p>
                @endif
            </section>
        @empty
            <p>Nenhum saldo registrado.</p>
        @endforelse
        @unless (config('bounties.enabled'))
            <p>Novas recargas estão pausadas enquanto os bounties estiverem indisponíveis.</p>
        @endunless
        @if ($quoteGateways !== [])
            <div class="grid gap-3 sm:grid-cols-2">
                @foreach (['topup' => 'Recarregar '.$currencyName, 'withdrawal' => 'Sacar saldo ganho'] as $kind => $label)
                    @continue($kind === 'topup' && ! config('bounties.enabled'))
                    <form method="POST" action="{{ route('cash.quote') }}" class="space-y-3 rounded-xl border border-zinc-800 p-4">
                        @csrf
                        <input type="hidden" name="kind" value="{{ $kind }}">
                        <h2 class="font-bold">{{ $label }}</h2>
                        @if (count($quoteGateways) > 1)
                            <label>Conta do provedor
                                <select name="gateway" class="block w-full rounded bg-zinc-900 p-2">
                                    @foreach ($quoteGateways as $identity)
                                        <option value="{{ $identity }}" @selected($identity === $defaultGateway)>{{ $identity }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @else
                            <input type="hidden" name="gateway" value="{{ $quoteGateways[0] }}">
                        @endif
                        <label>{{ $kind === 'topup' ? 'Valor em reais (mínimo R$ 5,00)' : 'Valor em '.$currencyName }}
                            <input name="amount" inputmode="decimal" required maxlength="9" class="block w-full rounded bg-zinc-900 p-2">
                        </label>
                        <button class="btn-outline">Conferir valor e taxas</button>
                    </form>
                @endforeach
            </div>
        @else
            <p>{{ config('bounties.enabled') ? 'Recargas e saques ainda não estão disponíveis.' : 'Saques ainda não estão disponíveis.' }}</p>
        @endif
        @if ($pending->total())
            <h2 class="text-xl font-bold">Operações pendentes</h2>
            @foreach ($pending as $operation)
                <form method="POST" action="{{ route('cash.execute', $operation->id) }}" class="flex flex-wrap items-center gap-2">
                    @csrf
                    <span>{{ $operation->kind === 'topup' ? 'Recarga' : 'Saque' }} de {{ $format($operation->units) }} {{ $currencyName }}</span>
                    <span>· {{ $operation->gateway }}</span>
                    @if ($operation->is_manual)
                        <span>Repasse manual em andamento</span>
                    @elseif (in_array($operation->gateway, $operation->kind === 'topup' ? $checkoutGateways : $gateways, true))
                        <button class="btn-outline">{{ $operation->kind === 'topup' ? 'Voltar ao pagamento' : 'Consultar saque' }}</button>
                    @endif
                    @if ($operation->kind === 'topup' && in_array($operation->gateway, $topUpLookups, true))
                        <button class="btn-outline" formaction="{{ route('cash.topup.refresh', $operation->id) }}">Consultar recarga</button>
                    @endif
                </form>
            @endforeach
            {{ $pending->withQueryString()->links() }}
        @endif
        <h2 class="text-xl font-bold">Extrato</h2>
        <ul class="divide-y divide-zinc-800">
            @forelse ($entries as $entry)
                <li class="py-3">
                    <p>{{ [
                        'topup' => 'Recarga confirmada', 'topup_reversed' => 'Recarga revertida pelo provedor',
                        'reserved' => 'Aporte reservado', 'paid_to_winner' => 'Aporte entregue',
                        'reward_earned' => 'Recompensa recebida', 'reservation_returned' => 'Reserva devolvida automaticamente',
                        'withdraw_reserved' => 'Saque solicitado', 'withdraw_paid' => 'Saque pago', 'withdraw_failed' => 'Saque não concluído: saldo liberado',
                    ][$entry->event] }} · {{ $entry->created_at }}</p>
                    @foreach (json_decode($entry->changes, true) as $bucket => $units)
                        @if ($units !== 0)
                            <span class="text-sm">{{ ['purchased' => 'Comprado', 'reserved' => 'Reservado', 'earned' => 'Ganho', 'withdrawing' => 'Em saque', 'reversal_debt' => 'Pendência'][$bucket] }}: {{ $units < 0 ? '−' : '+' }}{{ $format(abs($units)) }} {{ $currencyName }}. </span>
                        @endif
                    @endforeach
                    @if ($entry->event === 'topup_reversed')
                        <p class="text-sm text-zinc-400">Reversão confirmada: R$ {{ $format($entry->reversed_cents) }}.</p>
                    @endif
                    @if ($entry->quote && $entry->event !== 'withdraw_failed')
                        @php($charges = json_decode($entry->quote, true))
                        <p class="text-sm text-zinc-400">Bruto: R$ {{ $format($charges['gross']) }} · Provedor: R$ {{ $format($charges['provider_fee']) }} · Site: R$ {{ $format($charges['site_fee']) }} · Líquido: R$ {{ $format($charges['net']) }}</p>
                    @endif
                    @if ($entry->translation_bounty_id)
                        <a class="text-sm underline" href="{{ route('bounties.show', $entry->translation_bounty_id) }}">Ver bounty</a>
                    @endif
                </li>
            @empty
                <li>Nenhuma movimentação.</li>
            @endforelse
        </ul>
        {{ $entries->withQueryString()->links() }}
    </div>
@endsection
