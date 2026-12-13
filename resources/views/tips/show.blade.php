@extends('layouts.app')

@section('title', 'Enviar gorjeta')

@section('content')
<div class="mx-auto max-w-2xl rounded-2xl border border-zinc-800 bg-zinc-900 p-5 sm:p-8">
    <h1 class="text-2xl font-bold">Enviar gorjeta para {{ $creator->name }}</h1>
    <p class="mt-3 text-sm text-zinc-300">A gorjeta é opcional e não muda seu acesso ao site. A Stripe cobra diretamente na conta do criador. A comissão do site e a tarifa da Stripe saem da parcela do criador.</p>
    @if ($sandbox)
        <p class="mt-3 text-sm text-amber-300">Ambiente de teste. Nenhum dinheiro real será movimentado.</p>
    @endif
    @if ($isGuest)
        <p class="mt-3 text-sm text-zinc-300">Você pode enviar como visitante. Após pagar, guarde o link privado do comprovante, válido por 30 dias.</p>
    @else
        <p class="mt-3 text-sm text-zinc-300">Seu nome público aparecerá no relatório de gorjetas do criador e da administração.</p>
    @endif
    @error('guest_name')
        <p class="mt-2 text-sm text-red-300">{{ $message }}</p>
    @enderror
    <div class="mt-5 flex flex-col gap-3">
        @foreach ($quotes as $quote)
            @include('tips.checkout-form', ['quote' => $quote, 'custom' => false])
        @endforeach
        <section id="valor-personalizado" class="rounded-xl border border-zinc-800 p-4" aria-labelledby="titulo-valor-personalizado">
            <h2 id="titulo-valor-personalizado" class="font-semibold">Escolher outro valor</h2>
            <form method="GET" action="{{ route('tips.show', $creator) }}#valor-personalizado" class="mt-3 flex flex-wrap items-end gap-2">
                <label class="block text-sm">
                    Valor da gorjeta (R$)
                    @php($enteredAmount = old('custom_amount', request()->query('custom_amount')))
                    <input name="custom_amount" inputmode="decimal" maxlength="6" required placeholder="17,50"
                           aria-describedby="limites-gorjeta{{ $errors->has('custom_amount') ? ' erro-valor-gorjeta' : '' }}"
                           @if ($errors->has('custom_amount')) aria-invalid="true" @endif
                           value="{{ is_string($enteredAmount) ? $enteredAmount : '' }}"
                           class="mt-1 block w-full rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2">
                </label>
                <button type="submit" class="btn-outline">Revisar valor</button>
            </form>
            <p id="limites-gorjeta" class="mt-2 text-sm text-zinc-400">
                De R$ {{ number_format($minimumAmount / 100, 2, ',', '.') }} a R$ {{ number_format($maximumAmount / 100, 2, ',', '.') }}.
            </p>
            @error('custom_amount')
                <p id="erro-valor-gorjeta" class="mt-2 text-sm text-red-300">{{ $message }}</p>
            @enderror
            @if ($customQuote)
                <div class="mt-3">
                    @include('tips.checkout-form', ['quote' => $customQuote, 'custom' => true])
                </div>
            @endif
        </section>
    </div>
</div>
@endsection
