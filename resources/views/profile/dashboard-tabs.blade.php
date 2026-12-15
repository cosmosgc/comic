<nav class="flex flex-wrap gap-2 border-b border-zinc-800 pb-3" aria-label="Guias do meu painel">
    @foreach (['member.dashboard' => 'Visão geral', 'member.monetization' => 'Monetização', 'bounties.mine' => 'Meus bounties', 'cash.index' => 'Carteira '.config('cash.name')] as $route => $label)
        <a href="{{ route($route) }}" @class([
            'rounded-lg px-4 py-2 text-sm font-semibold',
            'bg-indigo-500/20 text-indigo-100' => request()->routeIs($route),
            'text-zinc-300 hover:bg-zinc-800' => ! request()->routeIs($route),
        ]) @if (request()->routeIs($route)) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
