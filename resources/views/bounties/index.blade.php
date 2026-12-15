@extends('layouts.app')
@section('title', 'Bounties de tradução')
@section('content')
    <div class="mx-auto max-w-5xl space-y-5">
        <h1 class="text-3xl font-bold">Bounties de tradução</h1>
        @if (config('bounties.enabled'))
            <p>Peça uma tradução, contribua com pontos ou envie uma tradução para revisão.</p>
        @else
            <p>Os bounties estão temporariamente pausados. Você ainda pode consultar os pedidos anteriores.</p>
        @endif
        <div class="flex flex-wrap gap-3">
            @if (config('bounties.enabled'))
                <a class="btn-primary" href="{{ route('bounties.create') }}">Pedir tradução</a>
            @endif
            @auth <a class="btn-outline" href="{{ route('bounties.mine') }}">Meus bounties</a> @endauth
        </div>
        <form class="flex flex-wrap items-end gap-3">
            <label>Idioma de destino <input class="block rounded bg-zinc-900 p-2" name="language" value="{{ request('language') }}"></label>
            <label>Estado
                <select class="block rounded bg-zinc-900 p-2" name="status">
                    <option value="">Todos</option>
                    @foreach (['open' => 'Aberto', 'approved' => 'Aprovado', 'expired' => 'Expirado', 'cancelled' => 'Cancelado'] as $value => $label)
                        <option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <button class="btn-outline">Filtrar</button>
        </form>
        <ul class="grid gap-3 sm:grid-cols-2">
            @forelse ($bounties as $bounty)
                <li class="rounded-xl border border-zinc-800 p-4">
                    <a class="font-semibold underline" href="{{ route('bounties.show', $bounty) }}">{{ $bounty->title }}</a>
                    <p class="text-sm">{{ $bounty->source_language }} → {{ $bounty->target_language }} · {{ $bounty->rewardLabel() }} · {{ $bounty->statusLabel() }}</p>
                </li>
            @empty
                <li>Nenhum pedido encontrado.</li>
            @endforelse
        </ul>
        {{ $bounties->links() }}
    </div>
@endsection
