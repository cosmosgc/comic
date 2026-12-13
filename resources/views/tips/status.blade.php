@extends('layouts.app')

@section('title', 'Situação da gorjeta')

@section('content')
<div class="mx-auto max-w-xl rounded-2xl border border-zinc-800 bg-zinc-900 p-5 sm:p-8">
    <h1 class="text-2xl font-bold">Gorjeta de R$ {{ number_format($tip->amount_cents / 100, 2, ',', '.') }}</h1>
    @if (! $tip->livemode)
        <p class="mt-2 text-sm text-amber-300">Ambiente de teste.</p>
    @endif
    @if ($tip->paid_at)
        <p class="mt-3 text-zinc-300">Pagamento confirmado pela Stripe.</p>
        @if ($tip->refunded_cents > 0)
            <p class="mt-2 text-zinc-300">Valor estornado: R$ {{ number_format($tip->refunded_cents / 100, 2, ',', '.') }}.</p>
        @endif
        @if ($tip->dispute_status)
            <p class="mt-2 text-zinc-300">Contestação: {{ $tip->dispute_status }}.</p>
        @endif
    @else
        <p class="mt-3 text-zinc-300">Aguardando confirmação da Stripe. Atualize a página em instantes.</p>
    @endif
    @if (request()->routeIs('tips.guest-receipt'))
        <p class="mt-3 text-sm text-zinc-400">Guarde o endereço desta página para acompanhar a gorjeta. O link é privado e vale por 30 dias a partir do início do pagamento.</p>
    @endif
</div>
@endsection
