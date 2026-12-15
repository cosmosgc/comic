@extends('layouts.admin-layout')

@section('title', 'Repasses pendentes')
@section('page-title', 'Repasses pendentes')

@section('content')
    @php($format = \App\Services\CashWallet::format(...))
    <div class="space-y-5">
        <a href="{{ route('admin.monetization') }}" class="admin-btn admin-btn-secondary">Voltar à monetização</a>
        @if (session('success'))
            <p role="status" class="admin-alert admin-alert-success">{{ session('success') }}</p>
        @endif
        @if ($errors->any())
            <p role="alert" class="admin-alert admin-alert-danger">{{ $errors->first() }}</p>
        @endif

        <section class="admin-card">
            <div class="admin-card-body space-y-3">
                <h2 class="text-lg font-semibold">Repasses manuais</h2>
                <p class="text-sm">Confirme a chave Pix com o titular, envie o valor indicado pelo seu banco e registre o ID EndToEnd do comprovante. Se o banco ainda estiver processando o Pix, mantenha a reserva até confirmar o resultado.</p>
                @forelse ($manual as $payment)
                    <div class="space-y-2 rounded-lg border border-zinc-300 p-3 dark:border-zinc-700">
                        <p class="font-semibold">{{ $payment->name ?? 'Conta removida' }}@if ($payment->handle) · <span>{{ '@'.$payment->handle }}</span>@endif · R$ {{ $format((int) $payment->net) }}</p>
                        <p class="text-sm">{{ ['pending' => 'Reservado', 'complete' => 'Pago', 'failed' => 'Reserva cancelada'][$payment->status] }}
                            · {{ $payment->operator_name ?? 'Operador removido' }}
                            · {{ \Illuminate\Support\Carbon::parse($payment->updated_at)->format('d/m/Y H:i') }}
                        </p>
                        @if ($payment->manual_pix_reference)
                            <p class="break-all text-sm">ID Pix: {{ $payment->manual_pix_reference }}</p>
                        @endif
                        @if ($payment->status === 'pending' && (! $payment->name || $payment->reversal_debt > 0))
                            <p role="status" class="text-sm">Confira a situação da carteira antes de enviar: a conta foi removida ou há uma pendência de recarga.</p>
                        @endif
                        @if (app()->isProduction() && $payment->status === 'pending' && (int) $payment->manual_operator_id === auth()->id())
                            <form method="POST" action="{{ route('admin.monetization.payouts.confirm', $payment->id) }}" class="flex flex-wrap items-end gap-2">
                                @csrf
                                <label><span class="admin-label">ID EndToEnd do Pix concluído</span>
                                    <input name="reference" class="admin-input" required minlength="32" maxlength="32" autocomplete="off">
                                </label>
                                <button type="submit" class="admin-btn admin-btn-primary">Registrar pagamento</button>
                            </form>
                            <form method="POST" action="{{ route('admin.monetization.payouts.cancel', $payment->id) }}" class="flex flex-wrap items-center gap-2">
                                @csrf
                                <label class="text-sm"><input type="checkbox" name="not_sent" value="1" required> Confirmo que não enviei o Pix.</label>
                                <button type="submit" class="admin-btn admin-btn-secondary">Cancelar reserva</button>
                            </form>
                        @endif
                    </div>
                @empty
                    <p>Nenhum repasse manual registrado.</p>
                @endforelse
                {{ $manual->withQueryString()->links() }}
            </div>
        </section>

        <section class="admin-card">
            <div class="admin-card-body space-y-3">
                <h2 class="text-lg font-semibold">Saldos ganhos disponíveis</h2>
                <p class="text-sm">A reserva separa o saldo ganho de uma carteira e fixa o valor em reais com a comissão de saque configurada, sem tarifa de provedor. Só são aceitos saldos de produção.</p>
                @forelse ($wallets as $wallet)
                    <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-zinc-300 p-3 dark:border-zinc-700">
                        <div>
                            <p class="font-semibold">{{ $wallet->name }}@if ($wallet->handle) · <span>{{ '@'.$wallet->handle }}</span>@endif</p>
                            <p class="text-sm">{{ $format((int) $wallet->earned) }} {{ config('cash.name') }} · {{ $wallet->gateway }}</p>
                        </div>
                        <form method="POST" action="{{ route('admin.monetization.payouts.store', $wallet->id) }}">
                            @csrf
                            <input type="hidden" name="units" value="{{ $wallet->earned }}">
                            <button type="submit" class="admin-btn admin-btn-secondary">Reservar para Pix manual</button>
                        </form>
                    </div>
                @empty
                    <p>Nenhum saldo ganho elegível para repasse manual.</p>
                @endforelse
                {{ $wallets->withQueryString()->links() }}
            </div>
        </section>

        <section class="admin-card">
            <div class="admin-card-body space-y-3">
                <h2 class="text-lg font-semibold">Aguardando conciliação no provedor</h2>
                <p class="text-sm">Estes repasses pertencem ao fluxo do provedor e podem já ter sido enviados. Consulte a situação antes de qualquer ação. Gorjetas cobradas diretamente na conta Stripe do criador não são dívidas da plataforma.</p>
                @forelse ($automatic as $withdrawal)
                    <p>{{ $withdrawal->name ?? 'Conta removida' }} · Saque {{ $withdrawal->id }} · <a class="underline" href="{{ route('admin.cash.report', ['account' => $withdrawal->gateway, 'kind' => 'withdrawal', 'status' => 'pending']) }}">Consultar carteira</a></p>
                @empty
                    <p>Nenhum saque automático aguardando conciliação.</p>
                @endforelse
                {{ $automatic->withQueryString()->links() }}
                @forelse ($bounties as $bounty)
                    <p>{{ $bounty->recipient_name ?? 'Conta removida' }} · R$ {{ $format((int) $bounty->reward_cents) }}
                        · <a class="underline" href="{{ route('bounties.show', $bounty->id) }}">{{ $bounty->title }}</a>
                        · {{ $bounty->payment_gateway }}
                    </p>
                @empty
                    <p>Nenhum bounty em reais aguardando conciliação.</p>
                @endforelse
                {{ $bounties->withQueryString()->links() }}
            </div>
        </section>
    </div>
@endsection
