@extends('layouts.app')
@section('title', 'Conferir operação da carteira')
@section('content')
    @php($format = \App\Services\CashWallet::format(...))
    @php($currencyName = config('cash.name'))
    <section class="mx-auto max-w-lg space-y-4 rounded-xl border border-zinc-800 p-5">
        <h1 class="text-2xl font-bold">{{ $operation->kind === 'topup' ? 'Conferir recarga' : 'Conferir saque' }}</h1>
        <dl class="grid grid-cols-2 gap-3">
            <dt>Conta do provedor</dt><dd>{{ $operation->gateway }}</dd>
            <dt>{{ $operation->kind === 'topup' ? 'Total a pagar' : 'Equivalente bruto' }}</dt><dd>R$ {{ $format($quote['gross']) }}</dd>
            <dt>Tarifa do provedor</dt><dd>R$ {{ $format($quote['provider_fee']) }}</dd>
            <dt>Comissão do site</dt><dd>R$ {{ $format($quote['site_fee']) }}</dd>
            <dt>Valor líquido</dt><dd>R$ {{ $format($quote['net']) }}</dd>
            <dt>Cotação</dt><dd>R$ {{ $format($quote['rate']) }} por {{ $currencyName }}</dd>
            <dt>{{ $operation->kind === 'topup' ? 'Saldo a creditar' : 'Saldo a debitar' }}</dt><dd>{{ $format($operation->units) }} {{ $currencyName }}</dd>
        </dl>
        <p class="text-sm text-zinc-400">Cotação válida por 15 minutos. Frações abaixo da menor unidade são arredondadas para baixo.</p>
        <form method="POST" action="{{ route('cash.execute', $operation->id) }}" class="flex flex-wrap gap-2">
            @csrf
            <button class="btn-primary">{{ $operation->kind === 'topup' ? 'Continuar para pagamento' : 'Confirmar saque' }}</button>
            <a class="btn-outline" href="{{ route('cash.index') }}">Voltar</a>
        </form>
    </section>
@endsection
