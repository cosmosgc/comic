@extends('layouts.app')
@section('title', $bounty->title)
@section('content')
    <article class="mx-auto max-w-3xl space-y-5">
        <a class="underline" href="{{ route('bounties.index') }}">Ver pedidos</a>
        <h1 class="text-3xl font-bold">{{ $bounty->title }}</h1>
        @if ($bounty->thumbnail)
            <img class="max-h-64 rounded-xl" src="{{ asset($bounty->thumbnail) }}" alt="Miniatura de {{ $bounty->title }}">
        @else
            <div class="rounded-xl border border-dashed border-zinc-700 p-5">Sem miniatura</div>
        @endif
        <p>{{ $bounty->source_language }} → {{ $bounty->target_language }} · {{ $bounty->statusLabel() }} · Prazo: {{ $bounty->deadline->format('d/m/Y H:i') }}</p>
        <a class="underline" href="{{ $bounty->source_url }}" rel="ugc noopener noreferrer" target="_blank">Abrir referência original</a>
        <p class="whitespace-pre-wrap">{{ $bounty->scope }}</p>
        @if ($bounty->tags) <p>Tags: {{ $bounty->tags }}</p> @endif
        <p class="font-semibold">{{ $bounty->rewardLabel() }} · {{ $bounty->rewardStatusLabel() }}</p>
        @if ($bounty->isCashReward())
            <p class="text-sm">A tradução precisa ser aprovada até o prazo exibido. Se o pedido encerrar sem aprovação, os apoiadores podem solicitar a devolução em Meus bounties.</p>
        @elseif ($bounty->usesWallet())
            <p class="text-sm">Se o prazo vencer sem aprovação, cada aporte volta automaticamente à carteira de quem contribuiu.</p>
        @endif
        @if ($winner) <p>Quem traduziu: {{ $winner->name }}</p> @endif
        @if ($bounty->comic_id) <a class="btn-primary" href="{{ route('comics.showById', $bounty->comic_id) }}">Ler tradução aprovada</a> @endif
        @if ($bounty->closing_reason) <p>{{ $bounty->closing_reason }}</p> @endif
        @if (session('success')) <p role="status">{{ session('success') }}</p> @endif
        @if (! config('bounties.enabled'))
            <p>Novos aportes e envios estão temporariamente pausados.</p>
        @elseif ($bounty->acceptsSubmissions())
            <div class="flex flex-wrap gap-3">
                <a class="btn-primary" href="{{ route('bounties.upload', $bounty) }}">Enviar tradução</a>
                @if ($bounty->user_id && auth()->id() === $bounty->user_id)
                    <a class="btn-outline" href="{{ route('bounties.edit', $bounty) }}">Editar bounty</a>
                @endif
            </div>
            @auth
                @if ($bounty->usesWallet())
                    <form method="POST" action="{{ route('cash.reserve', $bounty) }}" class="flex flex-wrap items-end gap-3">
                        @csrf
                        <input type="hidden" name="attempt" value="{{ Str::uuid() }}">
                        <label>{{ config('cash.name') }} comprado em {{ $bounty->payment_gateway }}: {{ \App\Services\CashWallet::format($walletBalance) }}
                            <input type="text" name="amount" required inputmode="decimal" maxlength="9" placeholder="4,20" class="block rounded bg-zinc-900 p-2">
                        </label>
                        <button class="btn-primary" @disabled($walletBalance === 0)>Reservar {{ config('cash.name') }}</button>
                        <a class="btn-outline" href="{{ route('cash.index') }}">Minha carteira</a>
                    </form>
                @elseif ($bounty->isCashReward())
                    @if ($cashAvailable)
                        <form method="POST" action="{{ route('bounties.payments.contribute', $bounty) }}" class="flex flex-wrap items-end gap-3">
                            @csrf
                            <input type="hidden" name="attempt" value="{{ Str::uuid() }}">
                            <label>Valor em reais
                                <input type="text" name="amount" required inputmode="decimal" maxlength="7" placeholder="10,00" class="block rounded bg-zinc-900 p-2">
                            </label>
                            <button class="btn-primary">Adicionar recompensa</button>
                        </form>
                        @error('amount')<p class="text-sm text-rose-300">{{ $message }}</p>@enderror
                    @else
                        <p>Os aportes em reais estão indisponíveis no momento.</p>
                    @endif
                @elseif (auth()->id() !== $bounty->user_id)
                    <form method="POST" action="{{ route('bounties.contribute', $bounty) }}" class="flex flex-wrap items-end gap-3">
                        @csrf
                        <input type="hidden" name="attempt" value="{{ Str::uuid() }}">
                        <label>Pontos · saldo: {{ $balance }}
                            <input name="points" type="number" min="1" max="{{ min(100000, $balance) }}" required class="block rounded bg-zinc-900 p-2">
                        </label>
                        <button class="btn-outline" @disabled($balance < 1)>Reservar pontos</button>
                    </form>
                @endif
            @endauth
        @endif
        @if ($submissions->isNotEmpty())
            <h2 class="font-bold">Minhas traduções</h2>
            @foreach ($submissions as $submission)
                <p><a class="underline" href="{{ route('bounties.submissions.show', $submission) }}">{{ $submission->title }} · {{ $submission->statusLabel() }}</a></p>
            @endforeach
        @endif
    </article>
@endsection
