{{-- Shared profile header card with banner background.
     Expects $user. Set $showEdit to show the Edit button (own profile). --}}
@php($bannerUrl = $user->banner_image_path ? asset($user->banner_image_path) : null)
@php($avatarUrl = $user->avatar_image_path ? asset($user->avatar_image_path) : Vite::asset('resources/images/default-avatar.svg'))
@php($theme = config('premium.themes.'.$user->profileTheme(), config('premium.themes.classic')))
@php($frame = config('premium.frames.'.$user->profileFrame(), config('premium.frames.none')))
@php($accent = config('premium.accents.'.$user->profileAccent(), config('premium.accents.default')))
@php($showPremiumBadge = $user->hasPremium() && $user->show_premium_badge)

<div @class([
    'mb-8 overflow-hidden rounded-2xl border bg-zinc-900 shadow-lg',
    'premium-highlight border-amber-400/40 shadow-amber-950/40' => $showPremiumBadge,
    $theme['border'] => ! $showPremiumBadge,
])>
    {{-- Banner --}}
    <div class="relative h-36 bg-gradient-to-r {{ $theme['banner'] }} sm:h-48">
        @if ($bannerUrl)
            <img src="{{ $bannerUrl }}" alt="Banner do perfil de {{ $user->name }}"
                 class="absolute inset-0 h-full w-full object-cover">
            <div class="absolute inset-0 bg-gradient-to-t from-zinc-900 via-zinc-900/20 to-transparent"></div>
        @endif
        @if ($showPremiumBadge)
            <div aria-hidden="true" class="pointer-events-none absolute inset-0 bg-[radial-gradient(ellipse_at_top_right,rgba(251,191,36,.42),transparent_65%)]"></div>
            <div aria-hidden="true" class="pointer-events-none absolute inset-x-0 bottom-0 h-px bg-linear-to-r from-transparent via-amber-300/70 to-transparent"></div>
        @endif
    </div>

    <div class="flex flex-col items-center px-6 pb-6 text-center">
        <img src="{{ $avatarUrl }}"
             alt="Avatar de {{ $user->name }}"
             class="relative z-10 -mt-12 h-24 w-24 rounded-full border-4 {{ $frame['class'] }} object-cover shadow-lg {{ $showPremiumBadge ? 'premium-avatar' : '' }}">

        <h2 class="mt-3 max-w-full break-words {{ $showPremiumBadge ? 'text-2xl font-extrabold tracking-tight sm:text-3xl' : 'text-xl font-semibold' }} {{ $accent['class'] ?: $theme['accent'] }}">{{ $user->name }}</h2>
        @if ($showPremiumBadge)
            <x-premium-badge class="mt-2" />
        @endif

        @php($progress = $user->levelProgress())
        <div class="mt-3 flex flex-wrap items-center justify-center gap-2">
            <span class="rounded-full bg-indigo-600 px-3 py-1 text-xs font-bold text-white">
                Nível {{ $progress['level'] }}
            </span>
            <span class="rounded-full bg-zinc-800 px-3 py-1 text-xs font-semibold text-zinc-300">
                {{ number_format($progress['exp']) }} XP
            </span>
            @if ((int) $user->current_streak > 0)
                <span class="rounded-full bg-amber-500/15 px-3 py-1 text-xs font-semibold text-amber-300"
                      title="Sequência de dias ativos — recorde: {{ $user->longest_streak }} dias">
                    🔥 {{ $user->current_streak }} dia(s)
                </span>
            @endif
        </div>

        <div class="mt-3 w-full max-w-md">
            <div class="h-2 w-full overflow-hidden rounded-full bg-zinc-800">
                <div class="h-full rounded-full bg-indigo-500" style="width: {{ $progress['percent'] }}%"></div>
            </div>
            <p class="mt-1 text-xs text-zinc-500">
                {{ $progress['into_level'] }}/{{ $progress['needed'] }} XP — faltam {{ number_format($progress['remaining']) }} para o nível {{ $progress['next_level'] }}
            </p>
        </div>

        <p class="mt-2 max-w-xl text-sm text-zinc-400">
            {{ $user->bio ?? 'Sem bio disponível' }}
        </p>

        @if ($canTip ?? false)
            <a href="{{ route('tips.show', $user) }}" class="btn-outline mt-4">Enviar gorjeta</a>
        @endif

        @php($featured = $user->featuredBadges())
        @if ($featured->isNotEmpty())
            @php($hasShowcase = is_array($user->showcase_badges) && $user->showcase_badges !== [])
            <div class="mt-5 w-full max-w-md">
                <h3 class="mb-2 text-sm font-semibold text-zinc-300">
                    @if ($hasShowcase)
                        Destaques ({{ $featured->count() }})
                    @else
                        Conquistas ({{ $featured->count() }}/{{ count(config('gamification.badges', [])) }})
                    @endif
                </h3>
                <div class="flex flex-wrap justify-center gap-2">
                    @foreach ($featured as $badge)
                        @php($def = $badge->definition())
                        <span title="{{ $def['label'] }} — {{ $def['description'] }}"
                              class="inline-flex items-center gap-1 rounded-full border border-zinc-700 bg-zinc-800/70 px-2.5 py-1 text-xs text-zinc-200">
                            <span>{{ $def['icon'] }}</span> {{ $def['label'] }}
                        </span>
                    @endforeach
                </div>
            </div>
        @endif

        {{-- Links --}}
        <div class="mt-4 w-full max-w-md">
            @if(isset($user->links) && count($user->links) > 0)
                <h3 class="mb-2 text-sm font-semibold text-zinc-300">Links</h3>
                <ul class="space-y-1">
                    @foreach($user->links as $link)
                        <li>
                            <a href="{{ $link }}"
                               target="_blank" rel="noopener"
                               class="break-all text-sm text-indigo-400 hover:underline">
                                {{ $link }}
                            </a>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="text-sm text-zinc-500">Nenhum link adicionado.</p>
            @endif
        </div>

        {{-- Public contact channels. Hidden methods stay visible to the owner
             with an "oculto" hint so the setting is easy to understand. --}}
        @php($contactMethods = $user->relationLoaded('contactMethods') ? $user->contactMethods : $user->contactMethods()->get())
        @php($visibleContacts = $contactMethods->filter(fn ($method) => $method->is_public || auth()->id() === $user->id))
        @if ($visibleContacts->isNotEmpty())
            <div class="mt-4 w-full max-w-md">
                <h3 class="mb-2 text-sm font-semibold text-zinc-300">Contato</h3>
                <div class="flex flex-wrap justify-center gap-2">
                    @foreach ($visibleContacts as $method)
                        @php($url = $method->url())
                        @php($label = $method->label ?: $method->typeLabel())
                        @if ($url)
                            <a href="{{ $url }}"
                               @if (\App\Support\ContactMethod::isExternalUrl($url)) target="_blank" rel="noopener" @endif
                               class="inline-flex items-center gap-1.5 rounded-full border border-zinc-700 bg-zinc-800/70 px-3 py-1 text-xs text-zinc-200 transition hover:border-indigo-500/60 hover:text-white">
                                <span aria-hidden="true">{{ \App\Support\ContactMethod::icon($method->type) }}</span>
                                <span class="font-semibold">{{ $label }}</span>
                                <span class="text-zinc-400">{{ $method->displayValue() }}</span>
                                @unless ($method->is_public)
                                    <span class="rounded bg-zinc-950 px-1 py-0.5 text-[10px] uppercase tracking-wide text-zinc-500">oculto</span>
                                @endunless
                            </a>
                        @else
                            <span class="inline-flex items-center gap-1.5 rounded-full border border-zinc-700 bg-zinc-800/70 px-3 py-1 text-xs text-zinc-200">
                                <span aria-hidden="true">{{ \App\Support\ContactMethod::icon($method->type) }}</span>
                                <span class="font-semibold">{{ $label }}</span>
                                <span class="text-zinc-400">{{ $method->displayValue() }}</span>
                                @unless ($method->is_public)
                                    <span class="rounded bg-zinc-950 px-1 py-0.5 text-[10px] uppercase tracking-wide text-zinc-500">oculto</span>
                                @endunless
                            </span>
                        @endif
                    @endforeach
                </div>
            </div>
        @elseif (auth()->id() === $user->id)
            <div class="mt-4 w-full max-w-md">
                <h3 class="mb-1 text-sm font-semibold text-zinc-300">Contato</h3>
                <p class="text-sm text-zinc-500">
                    Nenhuma forma de contato pública.
                    <a href="{{ route('profile.edit').'#contatos' }}" class="text-indigo-400 hover:underline">Adicionar</a>
                </p>
            </div>
        @endif

        @php($followsTab = $followsTab ?? false)
        @if ($followsTab)
            <div class="mt-4 flex items-center gap-5 text-sm">
                <a href="{{ request()->url() }}?tab=followers" class="transition hover:underline">
                    <span class="font-bold text-zinc-100" data-followers-count>{{ $followersCount ?? 0 }}</span>
                    <span class="text-zinc-500">seguidores</span>
                </a>
                <a href="{{ request()->url() }}?tab=following" class="transition hover:underline">
                    <span class="font-bold text-zinc-100">{{ $followingCount ?? 0 }}</span>
                    <span class="text-zinc-500">seguindo</span>
                </a>
            </div>
        @endif

        @auth
            @if ($canFollow ?? false)
                @php($followingNow = $isFollowing ?? false)
                <button type="button" data-style="chip"
                        onclick="toggleFollow('{{ route('users.follow', $user->getKey()) }}', this)"
                        data-following="{{ $followingNow ? '1' : '0' }}"
                        class="mt-4 inline-flex items-center rounded-lg px-4 py-2 text-sm font-semibold transition {{ $followingNow ? 'border border-zinc-700 text-zinc-200 hover:border-rose-700 hover:text-rose-300' : 'bg-indigo-600 text-white hover:bg-indigo-500' }}">
                    {{ $followingNow ? 'Seguindo' : 'Seguir' }}
                </button>
            @endif

            @if ($canMute ?? false)
                <form method="POST" action="{{ route('users.mute', $user->getKey()) }}" class="mt-3">
                    @csrf
                    <button type="submit"
                            class="inline-flex items-center rounded-lg border px-4 py-2 text-sm font-semibold transition {{ ($isMuted ?? false)
                                ? 'border-rose-700/60 text-rose-300 hover:border-zinc-700 hover:text-zinc-200'
                                : 'border-zinc-700 text-zinc-300 hover:border-rose-700 hover:text-rose-300' }}">
                        {{ ($isMuted ?? false) ? 'Deixar de silenciar' : 'Silenciar' }}
                    </button>
                </form>
            @endif
        @endauth

        @if (!empty($showEdit))
            <a href="{{ route('profile.edit') }}"
               class="mt-6 inline-flex items-center rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white transition hover:bg-indigo-500">
                Editar perfil
            </a>
        @endif
    </div>
</div>
