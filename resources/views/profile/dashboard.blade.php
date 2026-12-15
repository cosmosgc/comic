@extends('layouts.app')

@section('title', 'Meu painel')

@section('content')
<div class="mx-auto flex max-w-6xl flex-col gap-6">
    <header class="rounded-2xl border border-indigo-400/25 bg-linear-to-br from-indigo-950 via-zinc-900 to-zinc-900 p-5 sm:p-8">
        <p class="text-sm font-semibold text-indigo-200">Minha conta</p>
        <h1 class="mt-1 text-3xl font-extrabold tracking-tight">Meu painel</h1>
        <p class="mt-2 wrap-break-word text-sm text-zinc-300">Olá, {{ $user->name }}. Acompanhe seus comics e gerencie seu perfil por aqui.</p>
        <div class="mt-4 flex flex-wrap gap-2">
            <a href="{{ route('comics.create') }}" class="btn-primary">Publicar comic</a>
            <a href="{{ route('profile.show') }}" class="btn-outline">Meu perfil</a>
        </div>
    </header>

    @include('profile.dashboard-tabs')

    <dl class="grid grid-cols-2 gap-3 md:grid-cols-4" aria-label="Resumo da conta">
        @foreach ([
            'Meus comics' => [$comics->total(), '#meus-comics'],
            'Visualizações totais' => [$totalViews, '#meus-comics'],
            'Seguidores' => [$followersCount, route('profile.show', ['tab' => 'followers'])],
            'Seguindo' => [$followingCount, route('profile.show', ['tab' => 'following'])],
        ] as $label => [$value, $url])
            <div class="rounded-xl border border-zinc-800 bg-zinc-900 p-4">
                <dt class="text-sm text-zinc-400"><a href="{{ $url }}" class="hover:text-indigo-200 hover:underline">{{ $label }}</a></dt>
                <dd class="mt-2 text-2xl font-bold tabular-nums">{{ number_format($value, 0, ',', '.') }}</dd>
            </div>
        @endforeach
    </dl>

    <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
        <section id="meus-comics" class="scroll-mt-24 rounded-2xl border border-zinc-800 bg-zinc-900 p-4 sm:p-6" aria-labelledby="titulo-meus-comics">
            <h2 id="titulo-meus-comics" class="text-xl font-bold">Meus comics</h2>
            <p class="mt-1 text-sm text-zinc-400">Visualizações acumuladas por comic. Agendamentos também aparecem no seu painel.</p>

            <ul class="mt-4 divide-y divide-zinc-800">
                @forelse ($comics as $comic)
                    <li class="flex flex-wrap items-center justify-between gap-3 py-3">
                        <div class="flex min-w-0 flex-1 items-center gap-3">
                            @if ($comic->image_path)
                                <img src="{{ asset('storage/'.$comic->image_path) }}" alt="" loading="lazy"
                                     class="h-14 w-10 shrink-0 rounded-md bg-zinc-800 object-cover">
                            @endif
                            <div class="min-w-0">
                                <a href="{{ route('comics.showBySlug', $comic->slug) }}" class="block truncate font-semibold hover:text-indigo-200">{{ $comic->title }}</a>
                                <p class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-xs text-zinc-400">
                                    <span>{{ number_format($comic->view_count ?? 0, 0, ',', '.') }} visualizações</span>
                                    @if ($comic->isScheduled())
                                        <span class="text-amber-300">Agendado para {{ $comic->published_at->format('d/m/Y H:i') }}</span>
                                    @endif
                                    @if ($comic->isExclusive())
                                        <span class="text-fuchsia-300">Exclusivo para membros</span>
                                    @endif
                                </p>
                            </div>
                        </div>
                        <a href="{{ route('comics.edit', $comic) }}" aria-label="Editar {{ $comic->title }}"
                           class="btn-outline shrink-0 px-3 py-1.5">Editar</a>
                    </li>
                @empty
                    <li class="rounded-xl border border-dashed border-zinc-700 p-5 text-sm text-zinc-400">
                        Você ainda não publicou nenhum comic.
                    </li>
                @endforelse
            </ul>
            @if ($comics->hasPages())
                <div class="mt-4">{{ $comics->links() }}</div>
            @endif
        </section>

        <div class="flex min-w-0 flex-col gap-4">
            <section class="rounded-2xl border border-zinc-800 bg-zinc-900 p-5" aria-labelledby="configuracoes">
                <h2 id="configuracoes" class="text-lg font-bold">Configurações</h2>
                <ul class="mt-3 flex flex-col gap-3 text-sm">
                    <li><a href="{{ route('profile.edit') }}" class="text-indigo-200 hover:underline">Editar perfil, avatar, banner e preferências</a></li>
                    @if (config('premium.profile_themes') && (config('premium.enabled') || $user->hasPremium()))
                        <li><a href="{{ route('profile.edit') }}#aparencia" class="text-indigo-200 hover:underline">Tema, moldura e cor do perfil</a></li>
                    @endif
                    @if (\App\Support\OAuthProviders::configured() !== [])
                        <li><a href="{{ route('profile.edit') }}#contas" class="text-indigo-200 hover:underline">Contas conectadas ao login</a></li>
                    @endif
                </ul>
            </section>

            <section class="rounded-2xl border border-amber-400/25 bg-zinc-900 p-5" aria-labelledby="meu-premium">
                <h2 id="meu-premium" class="text-lg font-bold">Meu Premium</h2>
                @if ($hasSubscription)
                    <p class="mt-2 text-sm font-semibold text-amber-200">Assinatura ativa</p>
                @elseif ($user->premium_pix_expires_at?->isFuture())
                    <p class="mt-2 text-sm font-semibold text-amber-200">Premium por Pix até {{ $user->premium_pix_expires_at->format('d/m/Y') }}. Sem renovação automática.</p>
                @elseif ($user->hasPremium())
                    <p class="mt-2 text-sm font-semibold text-amber-200">Presente ativo até {{ $user->premium_gift_expires_at->format('d/m/Y') }}. Sem renovação automática.</p>
                @else
                    <p class="mt-2 text-sm text-zinc-400">Sem Premium ativo.</p>
                @endif

                <div class="mt-3 flex flex-col items-start gap-3 text-sm">
                    @if ($portalAvailable)
                        <form method="POST" action="{{ route('premium.portal') }}">
                            @csrf
                            <button type="submit" class="btn-outline text-left">Gerenciar ou cancelar na Stripe</button>
                        </form>
                        @if ($hasSubscription)
                            <p class="text-xs text-zinc-400">O portal da Stripe mostra as mudanças de plano disponíveis para sua assinatura.</p>
                        @endif
                    @endif
                    @if (! $hasSubscription && $subscriptionsAvailable)
                        <a href="{{ route('premium.index') }}#planos" class="btn-primary">Ver planos e assinar</a>
                    @endif
                    @if (! $user->hasPremium() && $pixAvailable)
                        <a href="{{ route('premium.index') }}#pix" class="btn-primary">Comprar Premium via Pix</a>
                    @endif
                    <a href="{{ route('premium.index') }}" class="text-indigo-200 hover:underline">Ver benefícios e detalhes</a>
                </div>
            </section>

            <section class="rounded-2xl border border-zinc-800 bg-zinc-900 p-5" aria-labelledby="presentes">
                <h2 id="presentes" class="text-lg font-bold">Presentes</h2>
                <div class="mt-3 flex flex-col items-start gap-3 text-sm">
                    @if ($giftsAvailable)
                        <a href="{{ route('premium.index') }}#presentear" class="text-indigo-200 hover:underline">Presentear alguém com Premium</a>
                    @else
                        <p class="text-zinc-400">A compra de presentes está indisponível no momento.</p>
                    @endif
                    <a href="{{ route('premium.index') }}#resgatar" class="text-indigo-200 hover:underline">Resgatar código ou ver meus presentes</a>
                </div>
            </section>

            <section id="gorjetas" class="rounded-2xl border border-zinc-800 bg-zinc-900 p-5">
                <h2 class="text-lg font-bold">Receber gorjetas</h2>
                @unless ($tipsAvailable)
                    <p class="mt-2 text-sm text-zinc-400">Ainda indisponível para novos pagamentos.</p>
                @endunless
                <a href="{{ route('member.monetization') }}" class="mt-2 inline-block text-sm text-indigo-200 hover:underline">Abrir Monetização</a>
            </section>
        </div>
    </div>
</div>
@endsection
