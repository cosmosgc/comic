@extends('layouts.app')

@section('title', 'Apoiar o site')

@section('content')
@php
    $pixPlans = array_intersect_key($pixOffers, \App\Services\PushinPayPremium::DURATIONS);
    $pixDonations = array_intersect_key($pixOffers, array_flip(['donation:small', 'donation:medium', 'donation:large']));
    $pixGifts = array_intersect_key($pixOffers, array_flip(['gift:1', 'gift:3', 'gift:12']));
@endphp
<div class="mx-auto max-w-3xl space-y-6">
    <header>
        <h1 class="text-3xl font-bold">Apoie a comunidade, se quiser</h1>
        <p class="mt-2 text-zinc-400">Comics, coleções, publicações e conversas continuam gratuitos. O apoio premium oferece benefícios opcionais, sem anúncios insistentes ou prioridade nas interações.</p>
    </header>

    @if (request('checkout') === 'success')
        <p class="rounded-lg border border-emerald-700 bg-emerald-900/30 p-4 text-sm text-emerald-200">Obrigado! A Stripe está confirmando sua assinatura. Atualize esta página em instantes.</p>
    @endif
    @if (request('checkout') === 'donation-returned')
        <p class="rounded-lg border border-emerald-700 bg-emerald-900/30 p-4 text-sm text-emerald-200">Você voltou da Stripe. Se concluiu o apoio avulso, confira a confirmação do pagamento na Stripe e o recibo, se estiver habilitado. Esta contribuição não ativa uma assinatura.</p>
    @endif
    @if (request('checkout') === 'gift-returned')
        <p class="rounded-lg border border-emerald-700 bg-emerald-900/30 p-4 text-sm text-emerald-200">Você voltou da Stripe. O código do presente só aparecerá aqui após a confirmação do pagamento. Atualize a página em instantes.</p>
    @endif
    @if (session('success'))
        <p class="rounded-lg border border-emerald-700 bg-emerald-900/30 p-4 text-sm text-emerald-200">{{ session('success') }}</p>
    @endif

    <section class="rounded-2xl border border-zinc-800 bg-zinc-900 p-6">
        <h2 class="text-xl font-semibold">O que o Premium oferece?</h2>
        <ul class="mt-3 list-inside list-disc space-y-2 text-sm text-zinc-300">
            @if (config('premium.profile_themes'))
                <li>Temas de cores, molduras de avatar e cores de destaque para personalizar seu perfil.</li>
            @endif
            <li>Escolha da capa de suas coleções entre os comics que já fazem parte delas.</li>
            @if (config('premium.forum_banners'))
                <li>Envio de novos banners personalizados para tópicos do fórum.</li>
            @endif
            @if (config('premium.early_access'))
                <li>Leitura de comics agendados até 1 mês antes do lançamento (usuários logados já têm 7 dias gratuitamente).</li>
            @endif
            <li>Um selo discreto de apoiador no seu perfil.</li>
        </ul>
        <p class="mt-4 text-sm text-zinc-500">Seu perfil atual, inclusive avatar e banner, continua disponível sem assinatura.</p>
    </section>

    @if (in_array($user->premium_status, ['active', 'trialing'], true))
        <div class="rounded-2xl border border-amber-700/50 bg-amber-900/10 p-6">
            <p class="font-semibold text-amber-200">Seu apoio está ativo. Obrigado!</p>
        </div>
    @elseif ($user->premium_pix_expires_at?->isFuture())
        <p class="rounded-lg border border-amber-700/50 p-4 text-amber-200">Seu Premium por Pix vale até {{ $user->premium_pix_expires_at->format('d/m/Y') }}.</p>
    @elseif ($available)
        <div id="planos" class="grid scroll-mt-24 gap-4 sm:grid-cols-2">
            @foreach (['monthly' => 'Mensal', 'yearly' => 'Anual'] as $plan => $label)
                @if (\App\Services\StripeBilling::amountInCents($plan) > 0)
                    <form method="POST" action="{{ route('premium.checkout') }}" class="rounded-2xl border border-zinc-800 bg-zinc-900 p-6">
                        @csrf
                        <input type="hidden" name="plan" value="{{ $plan }}">
                        <h2 class="text-xl font-semibold">Apoio {{ strtolower($label) }}</h2>
                        <p class="mt-2 text-2xl font-bold">{{ config('premium.currency') === 'BRL' ? 'R$' : (config('premium.currency') === 'USD' ? 'US$' : '€') }} {{ number_format(\App\Services\StripeBilling::amountInCents($plan) / 100, 2, ',', '.') }} <span class="text-sm font-normal text-zinc-400">/ {{ $plan === 'monthly' ? 'mês' : 'ano' }}</span></p>
                        <p class="mt-2 text-sm text-zinc-400">Confira o valor e a renovação antes de confirmar na Stripe.</p>
                        <button class="mt-5 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500">Escolher {{ strtolower($label) }}</button>
                    </form>
                @endif
            @endforeach
        </div>
    @elseif ($pixPlans === [])
        <p class="rounded-lg border border-zinc-800 p-4 text-sm text-zinc-400">A assinatura premium não está disponível no momento. Aproveite o site gratuitamente!</p>
    @endif
    @if ($pixPlans !== [] && ! $user->hasPremium())
        <section id="pix" class="grid scroll-mt-24 gap-4 sm:grid-cols-2" aria-label="Planos Premium via Pix">
            @foreach ($pixPlans as $offer => $amount)
                <form method="POST" action="{{ route('premium.pix.store') }}" class="rounded-2xl border border-zinc-800 bg-zinc-900 p-6">
                    @csrf
                    <input type="hidden" name="offer" value="{{ $offer }}">
                    <h2 class="text-xl font-semibold">{{ \App\Services\PushinPayPremium::DURATIONS[$offer] }} dias de Premium via Pix</h2>
                    <p class="mt-2 text-sm text-zinc-400">R$ {{ number_format($amount / 100, 2, ',', '.') }} · Pagamento único, sem renovação automática.</p>
                    <button class="btn-primary mt-4">Pagar com Pix</button>
                </form>
            @endforeach
        </section>
    @endif
    @if ($donationsAvailable || $pixDonations !== [])
        <section id="apoio-avulso" class="scroll-mt-24 rounded-2xl border border-zinc-800 bg-zinc-900 p-6">
            <h2 class="text-xl font-semibold">Apoio avulso, sem assinatura</h2>
            <p class="mt-2 text-sm text-zinc-400">Escolha um valor para contribuir uma única vez. Não há renovação automática nem benefícios Premium.</p>
            <div class="mt-4 grid gap-3 sm:grid-cols-3">
                @foreach (['small', 'medium', 'large'] as $option)
                    @php($pixAmount = $pixDonations['donation:'.$option] ?? null)
                    @if ($pixAmount || ($donationsAvailable && \App\Services\StripeBilling::donationAmountInCents($option) > 0))
                        <form method="POST" action="{{ route($pixAmount ? 'premium.pix.store' : 'premium.donate') }}">
                            @csrf
                            @if ($pixAmount)
                                <input type="hidden" name="offer" value="donation:{{ $option }}">
                            @else
                                <input type="hidden" name="option" value="{{ $option }}">
                            @endif
                            <button class="w-full rounded-lg border border-indigo-500 px-4 py-3 text-sm font-semibold text-indigo-100 hover:bg-indigo-900/40">
                                Apoiar com {{ config('premium.currency') === 'BRL' ? 'R$' : (config('premium.currency') === 'USD' ? 'US$' : '€') }} {{ number_format(\App\Services\StripeBilling::donationAmountInCents($option) / 100, 2, ',', '.') }}
                                @if ($pixAmount) via Pix @endif
                            </button>
                        </form>
                    @endif
                @endforeach
            </div>
        </section>
    @endif
    @if ($giftsAvailable || $pixGifts !== [])
        <section id="presentear" class="scroll-mt-24 rounded-2xl border border-zinc-800 bg-zinc-900 p-6">
            <h2 class="text-xl font-semibold">Presentear com premium</h2>
            <p class="mt-2 text-sm text-zinc-400">Pagamento único de 1, 3 ou 12 meses. Envie o código à pessoa presenteada; ela precisa entrar na própria conta para resgatar. O código vence um ano após a compra e não cria assinatura nem renovação para quem recebe.</p>
            <div class="mt-4 grid gap-3 sm:grid-cols-3">
                @foreach ([1, 3, 12] as $months)
                    @php($pixAmount = $pixGifts['gift:'.$months] ?? null)
                    @if ($pixAmount || ($giftsAvailable && \App\Services\StripeBilling::giftAmountInCents($months) >= 100 && \App\Services\StripeBilling::giftAmountInCents($months) <= 9999999))
                        <form method="POST" action="{{ route($pixAmount ? 'premium.pix.store' : 'premium.gifts.checkout') }}">
                            @csrf
                            @if ($pixAmount)
                                <input type="hidden" name="offer" value="gift:{{ $months }}">
                            @else
                                <input type="hidden" name="months" value="{{ $months }}">
                            @endif
                            <button class="w-full rounded-lg border border-violet-600 px-4 py-3 text-sm font-semibold text-violet-100 hover:bg-violet-900/30">
                                {{ $months }} {{ $months === 1 ? 'mês' : 'meses' }} · {{ config('premium.currency') }}
                                {{ number_format(\App\Services\StripeBilling::giftAmountInCents($months) / 100, 2, ',', '.') }}
                                @if ($pixAmount) via Pix @endif
                            </button>
                        </form>
                    @endif
                @endforeach
            </div>
            <p class="mt-2 text-xs text-zinc-500">Estornos e contestações invalidam o código ou o acesso presenteado.</p>
        </section>
    @endif
    @if ($pixPayments->isNotEmpty())
        <section class="rounded-2xl border border-zinc-800 bg-zinc-900 p-6">
            <h2 class="text-xl font-semibold">Meus pagamentos por Pix</h2>
            <ul class="mt-3 space-y-2">
                @foreach ($pixPayments as $payment)
                    <li>
                        <a class="text-sm underline" href="{{ route('premium.pix.show', $payment->id) }}">
                            {{ \Illuminate\Support\Carbon::parse($payment->created_at)->format('d/m/Y') }}
                            · R$ {{ number_format($payment->amount_cents / 100, 2, ',', '.') }}
                            · {{ ['pending' => 'Aguardando', 'paid' => 'Pago', 'refunded' => 'Estornado', 'expired' => 'Expirado'][$payment->status] }}
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
    <section id="resgatar" class="scroll-mt-24 rounded-2xl border border-zinc-800 bg-zinc-900 p-6">
        <h2 class="text-xl font-semibold">Resgatar presente</h2>
        <p class="mt-2 text-sm text-zinc-400">Códigos válidos ativam o acesso pelo prazo indicado, sem cobrança automática. Se já houver um presente ativo, aguarde o término antes de resgatar outro.</p>
        <form method="POST" action="{{ route('premium.gifts.redeem') }}" class="mt-3 flex flex-wrap gap-2">
            @csrf
            <input name="code" maxlength="32" value="{{ old('code') }}" placeholder="Código de 32 caracteres" aria-label="Código do presente"
                   class="min-w-56 flex-1 rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2 text-sm" required>
            <button class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500">Resgatar</button>
        </form>
        @error('code')<p class="mt-2 text-sm text-rose-400">{{ $message }}</p>@enderror
        @if ($user->premium_gift_expires_at?->isFuture())
            <p class="mt-3 text-sm text-emerald-300">Seu presente vale até {{ $user->premium_gift_expires_at->format('d/m/Y') }}.</p>
        @endif
        @foreach ($gifts as $gift)
            <p class="mt-3 rounded-lg border border-zinc-700 p-3 text-sm">
                Presente de {{ $gift->months }} mês(es):
                @if ($gift->codeForBuyer())
                    <span class="font-mono font-semibold">{{ $gift->codeForBuyer() }}</span>
                    · válido para resgate até {{ $gift->code_expires_at->format('d/m/Y') }}.
                @elseif ($gift->revoked_at)
                    estornado, código invalidado.
                @else
                    resgatado ou vencido.
                @endif
            </p>
        @endforeach
    </section>
    @if ($portalAvailable)
        <form method="POST" action="{{ route('premium.portal') }}">
            @csrf
            <button class="rounded-lg border border-zinc-700 px-4 py-2 text-sm text-zinc-200 hover:bg-zinc-800">Gerenciar ou cancelar assinatura na Stripe</button>
        </form>
    @endif
</div>
@endsection
