@extends('layouts.app')

@section('title', 'Monetização')

@section('content')
<div class="mx-auto flex max-w-6xl flex-col gap-5">
    <h1 class="text-3xl font-bold">Monetização</h1>
    @include('profile.dashboard-tabs')

    <section id="gorjetas" class="rounded-2xl border border-zinc-800 bg-zinc-900 p-5">
        <h2 class="text-xl font-bold">Receber gorjetas</h2>
        @if ($tipsAvailable && $tipSandbox)
            <p class="mt-2 text-sm text-amber-300">Ambiente de teste. Não há cobranças nem repasses reais.</p>
        @endif
        @if (! $tipsAvailable)
            <p class="mt-2 text-sm text-zinc-400">O recebimento de novas gorjetas está indisponível.</p>
        @elseif (! $tipEligible || $tipAccount?->disconnected_at)
            <p class="mt-2 text-sm text-zinc-400">Recebimento indisponível para esta conta. Entre em contato com o suporte.</p>
        @elseif ($tipAccount?->ready)
            <p class="mt-2 text-sm text-zinc-400">{{ $tipAccount->enabled ? 'Recebimento ativo.' : 'Recebimento pausado.' }}</p>
            <form method="POST" action="{{ route('tips.preferences') }}" class="mt-3">
                @csrf
                <input type="hidden" name="enabled" value="{{ $tipAccount->enabled ? 0 : 1 }}">
                <button type="submit" class="btn-outline">{{ $tipAccount->enabled ? 'Pausar recebimento' : 'Reativar recebimento' }}</button>
            </form>
        @else
            <p class="mt-2 text-sm text-zinc-400">Para receber em reais, conclua o cadastro e a verificação na Stripe.</p>
            <form method="POST" action="{{ route('tips.onboarding') }}" class="mt-3 flex flex-col items-start gap-3">
                @csrf
                <label class="flex items-start gap-2 text-sm">
                    <input type="checkbox" name="eligible" value="1" required>
                    Confirmo que tenho 18 anos ou mais e estou estabelecido no Brasil.
                </label>
                @error('eligible')
                    <p class="text-sm text-red-300">{{ $message }}</p>
                @enderror
                <button type="submit" class="btn-outline">{{ $tipAccount ? 'Continuar cadastro na Stripe' : 'Cadastrar na Stripe' }}</button>
            </form>
        @endif
        @if ($tipAccount?->stripe_account_id)
            <a href="https://dashboard.stripe.com/" class="mt-3 inline-block text-sm text-indigo-200 hover:underline">Consultar saldo e repasses na Stripe</a>
        @endif
    </section>

    <section class="rounded-2xl border border-zinc-800 bg-zinc-900 p-5">
        <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
            <h2 class="text-xl font-bold">Relatório mensal de gorjetas</h2>
            <form class="flex flex-wrap items-end gap-2" method="GET" action="{{ route('member.monetization') }}">
                @if ($canViewSandbox)
                    <label class="text-sm">Ambiente
                        <select name="environment" class="block rounded-lg border border-zinc-700 bg-zinc-950 p-2">
                            <option value="live" @selected($environment === 'live')>Produção</option>
                            <option value="sandbox" @selected($environment === 'sandbox')>Sandbox</option>
                        </select>
                    </label>
                @endif
                <label class="text-sm">Mês do pagamento (UTC)
                    <input type="month" name="month" value="{{ $month }}" required class="block rounded-lg border border-zinc-700 bg-zinc-950 p-2">
                </label>
                <button class="btn-outline" type="submit">Consultar</button>
            </form>
        </div>
        @error('month')
            <p class="mb-3 text-sm text-red-300">{{ $message }}</p>
        @enderror
        @error('environment')
            <p class="mb-3 text-sm text-red-300">{{ $message }}</p>
        @enderror
        @include('tips.report-summary')
        @include('tips.report-table', ['showCreator' => false])
    </section>
</div>
@endsection
