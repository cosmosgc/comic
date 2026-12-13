<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#09090b">
    <title>{{ $comic->title }} - Comic Reader</title>
    @php
        $metaTitle = $comic->title;
        $metaDescription = \Illuminate\Support\Str::limit(
            strip_tags($comic->description ?: $comic->author ?: 'Leia este comic online.'),
            200
        );
        $metaImage = $comic->image_path
            ? asset('storage/'.$comic->image_path)
            : Vite::asset('resources/images/icon.png');
    @endphp
    <meta name="description" content="{{ $metaDescription }}">
    <meta property="og:type" content="article">
    <meta property="og:site_name" content="{{ config('app.site_title') }}">
    <meta property="og:locale" content="pt_BR">
    <meta property="og:title" content="{{ $metaTitle }}">
    <meta property="og:description" content="{{ $metaDescription }}">
    <meta property="og:image" content="{{ $metaImage }}">
    <meta property="og:image:alt" content="{{ $metaTitle }}">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $metaTitle }}">
    <meta name="twitter:description" content="{{ $metaDescription }}">
    <meta name="twitter:image" content="{{ $metaImage }}">
    <style>
        body {
            margin: 0;
            padding: 0;
            background-color: #1a1a1a;
            color: #fff;
            font-family: sans-serif;
        }
        .comic-header {
            padding: 4rem clamp(12px, 4vw, 40px) 1.5rem;
            background: radial-gradient(ellipse at top left, #24213d, transparent 65%), #151519;
            border-bottom: 1px solid #303039;
        }
        .comic-header__inner {
            display: grid;
            gap: 1.25rem;
            max-width: 960px;
            margin-inline: auto;
        }
        .comic-header__intro {
            display: flex;
            align-items: center;
            gap: clamp(12px, 3vw, 28px);
        }
        .comic-header__cover {
            width: clamp(68px, 15vw, 132px);
            aspect-ratio: 3 / 4;
            flex-shrink: 0;
            object-fit: cover;
            border: 1px solid #4a4658;
            border-radius: 12px;
            background: #18181c;
        }
        .comic-header__identity {
            min-width: 0;
        }
        .comic-header__eyebrow {
            margin: 0 0 0.5rem;
            color: #c4b5fd;
            font-size: 0.75rem;
            font-weight: 700;
            letter-spacing: 0.14em;
            text-transform: uppercase;
        }
        .comic-header h1 {
            margin: 0;
            font-size: clamp(1.25rem, 4vw, 2.75rem);
            line-height: 1.12;
            overflow-wrap: anywhere;
        }
        .comic-header__credits,
        .comic-header__badges {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem 1rem;
            margin: 0.75rem 0 0;
        }
        .comic-header__credits {
            color: #d4d4df;
            font-size: 0.9rem;
            overflow-wrap: anywhere;
        }
        .comic-header__badge {
            display: inline-block;
            min-width: 0;
            padding: 0.35rem 0.65rem;
            border: 1px solid #414155;
            border-radius: 999px;
            background: #262638;
            color: #e4e0ff;
            font-size: 0.8rem;
            line-height: 1.4;
            text-decoration: none;
        }
        .comic-header__badge--schedule {
            border-color: #685234;
            background: #31271c;
            color: #ffdfaa;
        }
        .comic-header__badge--market:hover {
            text-decoration: underline;
        }
        .comic-header__uploader {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 0.85rem 1.25rem;
            padding: 0.9rem 1rem;
            border: 1px solid #373741;
            border-radius: 14px;
            background: #1f1f27;
        }
        .comic-header__profile {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            min-width: 0;
            color: #fff;
            text-decoration: none;
        }
        .comic-header__profile:hover strong {
            text-decoration: underline;
        }
        .comic-header__profile img {
            width: 44px;
            height: 44px;
            flex-shrink: 0;
            border-radius: 50%;
            object-fit: cover;
            background: #333340;
        }
        .comic-header__profile span {
            display: grid;
            gap: 0.2rem;
            overflow-wrap: anywhere;
        }
        .comic-header__uploader-label,
        .comic-header__tip-note {
            margin: 0;
            color: #c4c4d0;
            font-size: 0.8rem;
        }
        .comic-header__tip {
            display: grid;
            justify-items: start;
            gap: 0.35rem;
            max-width: 100%;
        }
        .comic-header__tip-link {
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
            padding: 0.55rem 0.8rem;
            border: 1px solid #60508d;
            border-radius: 9px;
            background: #352957;
            color: #f1eaff;
            font: inherit;
            font-size: 0.85rem;
            text-align: left;
            text-decoration: none;
        }
        .comic-header__tip-link svg {
            width: 1rem;
            height: 1rem;
            flex-shrink: 0;
        }
        a.comic-header__tip-link:hover {
            background: #49366e;
        }
        .comic-header__tip-link:disabled {
            border-color: #484854;
            background: #292932;
            color: #c4c4d0;
        }
        .comic-header__tip-note a {
            color: #ddd6fe;
        }
        .comic-header__tip-status {
            display: flex;
            align-items: flex-start;
            gap: 0.45rem;
            padding: 0.45rem 0.6rem;
            border: 1px solid #685234;
            border-radius: 8px;
            background: #31271c;
            color: #ffdfaa;
            line-height: 1.4;
        }
        .comic-header__tip-status svg {
            width: 1rem;
            height: 1rem;
            flex-shrink: 0;
        }
        .comic-header__description {
            max-width: 75ch;
            margin: 0;
            color: #dddde6;
            font-size: 0.95rem;
            line-height: 1.65;
            overflow-wrap: anywhere;
        }
        .comic-meta {
            margin-top: 10px;
            font-size: 0.9em;
        }
        /* Links in a description (the importer links the E-Hentai uploader). */
        .desc-link {
            color: #7dd3fc;
            text-decoration: underline;
        }
        .tags, .collections {
            display: grid;
            gap: 0.45rem;
        }
        .tag-group, .collections {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 0.35rem 0.5rem;
        }
        .tag-group strong, .collections strong {
            color: #bcbcc9;
            font-size: 0.8rem;
        }
        .tag, .collection {
            display: inline-block;
            background-color: #30303a;
            color: #fff;
            padding: 0.3rem 0.6rem;
            border-radius: 999px;
            font-size: 0.8rem;
            overflow-wrap: anywhere;
        }
        .comic-container {
            display: flex;
            flex-direction: column;
            align-items: center;
            padding: 20px;
        }
        .comic-container img {
            width: 100%;
            max-width: 820px;
            height: auto;
            margin-bottom: 20px;
            border-radius: 8px;
        }

        /* ---------- Mobile ---------- */
        @media (max-width: 640px) {
            .comic-header {
                padding-bottom: 1rem;
            }
            .comic-header .engage-row {
                position: relative;
            }
            .comic-header .dropdown {
                position: static;
            }
            .comic-header .dropdown-panel {
                min-width: min(220px, 100%);
                max-width: min(320px, 100%);
                box-sizing: border-box;
            }
            .comic-container {
                padding: 12px 8px;
            }
            .comic-container img {
                margin-bottom: 12px;
                border-radius: 6px;
            }
            .back-button,
            .back-to-top-button,
            .progress-indicator {
                top: 8px;
                font-size: 0.75em;
                padding: 6px 9px;
            }
            .back-to-top-button {
                left: 94px;
            }
            .comments-fab {
                bottom: 16px;
                right: 16px;
                padding: 12px 18px;
            }
            .engage-btn {
                padding: 10px 16px;
                font-size: 0.9em;
            }
            /* Bottom-sheet comments on phones */
            .modal-backdrop {
                padding: 0;
                align-items: flex-end;
            }
            .modal-panel {
                border-radius: 16px 16px 0 0;
                max-height: 92vh;
                padding: 16px;
            }
        }
        .progress-indicator {
        position: fixed;
        top: 10px;
        right: 10px;
        background-color: rgba(50, 50, 50, 0.8);
        padding: 8px 12px;
        border-radius: 5px;
        font-size: 0.9em;
        z-index: 1000;
        }
        .back-button {
            position: fixed;
            top: 10px;
            left: 10px;
            background-color: rgba(50, 50, 50, 0.8);
            padding: 8px 12px;
            border-radius: 5px;
            font-size: 0.9em;
            color: #fff;
            text-decoration: none;
            z-index: 1000;
        }
        .back-button:hover {
            background-color: rgba(80, 80, 80, 0.8);
        }
        .back-to-top-button {
            position: fixed;
            top: 10px;
            left: 110px;
            color: white;
            border: none;
            background-color: rgba(50, 50, 50, 0.8);
            padding: 6px 12px;
            border-radius: 4px;
            cursor: pointer;
            font-size: 14px;
            transition: background-color 0.2s;
        }

        .back-to-top-button:hover {
            background-color: #666;
        }

        /* `img.magnified` (not `.magnified`) so this beats the
           `.comic-container img { max-width: 820px }` cap above: same
           specificity, declared later, so the full-width zoom applies. */
        img.magnified {
            width: 100%;
            max-width: 100%;
            height: auto;
            max-height: none;
            object-fit: contain;
            cursor: zoom-out;
            transition: width 0.3s ease, transform 0.3s ease;
            z-index: 1000;
            position: relative;
        }

        .engage-row {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            justify-content: flex-start;
            align-items: center;
            padding-top: 1rem;
            border-top: 1px solid #373741;
        }
        .engage-btn {
            background-color: rgba(50, 50, 50, 0.9);
            color: #fff;
            border: 1px solid #555;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 0.85em;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .engage-btn:hover {
            background-color: rgba(80, 80, 80, 0.9);
        }
        .engage-btn.active {
            border-color: #e11d48;
            color: #fda4af;
        }
        .engage-btn.fav-active {
            border-color: #f59e0b;
            color: #fcd34d;
        }
        .comments-fab {
            position: fixed;
            bottom: 20px;
            right: 20px;
            background-color: rgba(50, 50, 50, 0.92);
            color: #fff;
            border: 1px solid #555;
            padding: 10px 16px;
            border-radius: 24px;
            font-size: 0.9em;
            cursor: pointer;
            z-index: 1000;
        }
        .comments-fab:hover {
            background-color: rgba(80, 80, 80, 0.95);
        }
        .modal-backdrop {
            position: fixed;
            inset: 0;
            background-color: rgba(0, 0, 0, 0.7);
            z-index: 2000;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        .modal-backdrop.hidden {
            display: none;
        }
        .modal-panel {
            background-color: #2a2a2a;
            color: #fff;
            border-radius: 12px;
            max-width: 640px;
            width: 100%;
            max-height: 88vh;
            overflow-y: auto;
            padding: 20px;
        }
        .modal-panel textarea {
            width: 100%;
            box-sizing: border-box;
            background-color: #1a1a1a;
            color: #fff;
            border: 1px solid #555;
            border-radius: 8px;
            padding: 8px;
            font-family: sans-serif;
        }
        .comment-item {
            border-top: 1px solid #444;
            padding: 10px 0;
        }
        .comment-item .meta {
            font-size: 0.8em;
            color: #bbb;
            margin-bottom: 4px;
        }
        .comment-item .meta .lvl-chip {
            display: inline-block;
            margin-left: 4px;
            padding: 0 5px;
            border-radius: 999px;
            background: rgba(99, 102, 241, 0.25);
            color: #c7d2fe;
            font-weight: 700;
        }
        .comment-item .actions {
            margin-top: 6px;
            display: flex;
            gap: 12px;
            font-size: 0.8em;
        }
        .comment-item .actions button {
            background: none;
            border: none;
            color: #999;
            cursor: pointer;
            padding: 0;
        }
        .comment-item .actions button:hover {
            color: #fff;
        }
        .dropdown {
            position: relative;
            display: inline-block;
        }
        .dropdown-panel {
            position: absolute;
            bottom: calc(100% + 6px);
            /* Anchored to the button's right edge. A centred panel
               (left:50% + translateX(-50%)) sticks out of the viewport on
               narrow screens and scrolls the whole page sideways. */
            left: auto;
            right: 0;
            width: max-content;
            min-width: 220px;
            max-width: min(320px, calc(100vw - 24px));
            background-color: #2a2a2a;
            border: 1px solid #555;
            border-radius: 8px;
            max-height: 260px;
            overflow-y: auto;
            z-index: 2001;
            padding: 6px;
            text-align: left;
        }
        .dropdown-panel.hidden {
            display: none;
        }
        .comic-header .dropdown-panel {
            left: 0;
            right: auto;
        }
        .dropdown-panel label {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 6px 8px;
            font-size: 0.85em;
            cursor: pointer;
            border-radius: 6px;
        }
        .dropdown-panel label:hover {
            background-color: #3a3a3a;
        }

    </style>
    
</head>
<body>
    
<a href="{{ url()->previous() }}" class="back-button">← Voltar</a>
<button type="button" onclick="topFunction()" id="backToTopButton" class="back-to-top-button">↑ Topo</button>
<div class="progress-indicator" id="progress">Página 1 de {{ $comic->pages->count() }}</div>
<button type="button" id="commentsFab" class="comments-fab" title="Ler e escrever comentários">Comentários</button>

<div id="infoModal" class="modal-backdrop hidden" role="dialog" aria-modal="true" aria-label="Informações e comentários do comic">
    <div class="modal-panel">
        <div style="display:flex;justify-content:space-between;align-items:center;">
            <h2 style="margin:0;">{{ $comic->title }}</h2>
            <button type="button" id="infoModalClose" class="engage-btn" title="Fechar">✕</button>
        </div>
        <p class="comic-meta">By {{ $comic->author ?? 'Unknown Author' }} · Views: {{ $comic->view_count }}</p>
        @if ($comic->description)
            <p>{!! \App\Support\DescriptionText::render($comic->description) !!}</p>
        @endif

        <h3>Comentários (<span id="modalCommentCount">{{ $comic->comments_count ?? 0 }}</span>)</h3>
        <div id="commentsList"></div>
        <div style="display:flex;gap:8px;justify-content:center;margin:10px 0;">
            <button type="button" id="commentsPrev" class="engage-btn">← Mais novos</button>
            <span id="commentsPage" style="align-self:center;font-size:0.85em;"></span>
            <button type="button" id="commentsNext" class="engage-btn">Mais antigos →</button>
        </div>

        @auth
            <textarea id="commentBox" rows="3" maxlength="2000" placeholder="Escreva um comentário... (Enter envia, Shift+Enter pula linha)"></textarea>
            <div style="text-align:right;margin-top:8px;">
                <button type="button" id="commentSubmit" class="engage-btn">Comentar</button>
            </div>
        @else
            <p><a href="{{ route('login') }}" style="color:#fff;">Entre</a> para participar da discussão.</p>
        @endauth
    </div>
</div>

<header class="comic-header" aria-labelledby="comic-title">
    <div class="comic-header__inner">
        @php
            $viewerIsOwnerOrAdmin = auth()->user()?->can('update', $comic) ?? false;
            $isScheduled = $comic->isScheduled();
            $isExclusive = $comic->isExclusive();
            $marketplaceListing = $comic->activeMarketplaceListing();
            $tagGroups = $comic->tagsGroupedByCategory();
        @endphp
        <div class="comic-header__intro">
            @if ($comic->image_path)
                <img class="comic-header__cover" src="{{ $metaImage }}" alt="">
            @endif
            <div class="comic-header__identity">
                <p class="comic-header__eyebrow">Leitor de comics</p>
                <h1 id="comic-title">{{ $comic->title }}</h1>
                <p class="comic-header__credits">
                    <span>Por {{ $comic->author ?? 'autor desconhecido' }}</span>
                    <span>Visualizações: {{ $comic->view_count }}</span>
                </p>
                @if ($isExclusive || $isScheduled || $marketplaceListing)
                    <div class="comic-header__badges">
                        @if ($isExclusive)
                            <span class="comic-header__badge">Exclusivo para membros</span>
                        @endif
                        @if ($isScheduled && $viewerIsOwnerOrAdmin)
                            <span class="comic-header__badge comic-header__badge--schedule">
                                Agendado para {{ $comic->published_at->format('d/m/Y H:i') }} — visível só para você e admins
                            </span>
                        @elseif ($isScheduled)
                            <span class="comic-header__badge">
                                Pré-estreia para {{ auth()->user()?->hasPremium() && config('premium.early_access') ? 'apoiadores premium' : 'membros' }}
                                — liberação pública em {{ $comic->published_at->format('d/m/Y H:i') }}
                            </span>
                        @endif
                        @if ($marketplaceListing)
                            <a href="{{ $marketplaceListing->url() }}" class="comic-header__badge comic-header__badge--market">
                                À venda no Mercado — {{ $marketplaceListing->priceShort() }}
                            </a>
                        @endif
                    </div>
                @endif
            </div>
        </div>

        @if ($comic->user)
            <div class="comic-header__uploader">
                <a class="comic-header__profile" href="{{ route('profile.public.show.username', ['username' => $comic->user->name]) }}">
                    <img src="{{ $comic->user->avatar_image_path ? asset($comic->user->avatar_image_path) : Vite::asset('resources/images/default-avatar.svg') }}" alt="">
                    <span>
                        <small class="comic-header__uploader-label">Publicado por</small>
                        <strong>{{ $comic->user->name }}</strong>
                    </span>
                </a>
                <div class="comic-header__tip">
                    @if ($tipUnavailableReason)
                        <button type="button" class="comic-header__tip-link" aria-describedby="uploader-tip-status" disabled>
                            <svg aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path stroke-linecap="round" stroke-linejoin="round" d="M12 7v10m2.5-8H11a1.5 1.5 0 0 0 0 3h2a1.5 1.5 0 0 1 0 3H9.5"/></svg>
                            Enviar gorjeta para quem publicou
                        </button>
                        <p id="uploader-tip-status" class="comic-header__tip-note comic-header__tip-status">
                            <svg aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path stroke-linecap="round" d="M12 11v5m0-8h.01"/></svg>
                            <span>{{ $tipUnavailableReason }}</span>
                        </p>
                        @if (auth()->id() === $comic->user->id)
                            <p class="comic-header__tip-note"><a href="{{ route('member.monetization') }}#gorjetas">Configurar recebimento no Meu painel</a></p>
                        @endif
                    @else
                        <a href="{{ route('tips.show', $comic->user) }}" class="comic-header__tip-link">
                            <svg aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path stroke-linecap="round" stroke-linejoin="round" d="M12 7v10m2.5-8H11a1.5 1.5 0 0 0 0 3h2a1.5 1.5 0 0 1 0 3H9.5"/></svg>
                            Enviar gorjeta para quem publicou
                        </a>
                    @endif
                </div>
            </div>
        @else
            <p class="comic-header__uploader-label">Publicador desconhecido</p>
        @endif

        @if ($comic->description)
            <p class="comic-header__description">{!! \App\Support\DescriptionText::render($comic->description) !!}</p>
        @endif

        @if ($tagGroups->isNotEmpty())
            <div class="tags">
                @foreach ($tagGroups as $groupLabel => $groupTags)
                    <div class="tag-group">
                        <strong>{{ $groupLabel }}:</strong>
                        @foreach ($groupTags as $tag)
                            @include('components.tag-pill', ['tag' => $tag, 'class' => 'tag'])
                        @endforeach
                    </div>
                @endforeach
            </div>
        @endif

        @if ($visibleCollections->isNotEmpty())
            <div class="collections">
                <strong>Coleções:</strong>
                @foreach ($visibleCollections as $collection)
                    <span class="collection">{{ $collection->name }}</span>
                @endforeach
            </div>
        @endif

        <div class="engage-row">
            @auth
                @if ($viewerIsOwnerOrAdmin)
                    <a class="engage-btn" href="{{ route('comics.edit', $comic->id) }}" title="Editar este comic">✎ Editar</a>
                @endif
                <button type="button" id="likeBtn" class="engage-btn {{ ($liked ?? false) ? 'active' : '' }}" title="Curtir este comic">
                    <span id="likeHeart">{{ ($liked ?? false) ? '♥' : '♡' }}</span>
                    <span id="likeCount">{{ $comic->liked_by_users_count ?? 0 }}</span>
                </button>
                <button type="button" id="favBtn" class="engage-btn" title="Favoritar">★ Favorito</button>
                <div class="dropdown">
                    <button type="button" id="collectionsBtn" class="engage-btn" title="Adicionar a uma coleção">＋ Coleções</button>
                    <div id="collectionsPanel" class="dropdown-panel hidden"></div>
                </div>
            @else
                <a class="engage-btn" href="{{ route('login') }}" title="Entre para curtir">♡ <span>{{ $comic->liked_by_users_count ?? 0 }}</span></a>
            @endauth
            <button type="button" id="commentsBtn" class="engage-btn" title="Ler e escrever comentários">
                Comentários (<span id="headerCommentCount">{{ $comic->comments_count ?? 0 }}</span>)
            </button>
        </div>
    </div>
</header>

<div class="comic-container">
    @foreach ($comic->pages as $page)
        <a id="page-{{ $page->page_number }}"></a>
        <img 
            src="{{ asset('storage/' . $page->image_path) }}" 
            data-page="{{ $page->page_number }}"
            id="page-{{ $page->page_number }}"
            alt="Page {{ $page->page_number }}"
            loading="lazy"
        >
    @endforeach
</div>


<script>
        let pages = 0;
        let totalPages = 1;
        let progress = document.getElementById('progress');
        var comicId = '{{ $comic->id }}'; // Get comic ID from the backend
        var storedPage = getCookie("comic_" + comicId + "_page");



    document.addEventListener('DOMContentLoaded', () => {
         pages = Array.from(document.querySelectorAll('.comic-container img'));
         totalPages = pages.length;
         progress = document.getElementById('progress');
         scrollToPage(storedPage);

        
    });
    function topFunction() {
     window.scrollTo({
            top: 0,
            behavior: 'smooth'
        });
    }

    function setCookie(name, value, days) {
            var expires = "";
            if (days) {
                var date = new Date();
                date.setTime(date.getTime() + (days * 24 * 60 * 60 * 1000));
                expires = "; expires=" + date.toUTCString();
            }
            document.cookie = name + "=" + (value || "") + expires + "; path=/";
        }

        // Function to get a cookie
        function getCookie(name) {
            var nameEQ = name + "=";
            var ca = document.cookie.split(';');
            for (var i = 0; i < ca.length; i++) {
                var c = ca[i];
                while (c.charAt(0) == ' ') c = c.substring(1, c.length);
                if (c.indexOf(nameEQ) == 0) return c.substring(nameEQ.length, c.length);
            }
            return null;
        }

        // Function to erase a cookie
        function eraseCookie(name) {
            document.cookie = name + '=; Max-Age=-99999999;';
        }

    function updateProgress(currentPage) {
            setCookie("comic_" + comicId + "_page", currentPage, 30);
            progress.textContent = `Página ${currentPage} de ${totalPages}`;
        }

        function scrollToPage(pageNumber) {
            const anchor = document.getElementById(`page-${pageNumber}`);
            if (anchor) {
                window.location.hash = `page-${pageNumber}`;
                anchor.scrollIntoView({ behavior: 'smooth', block: 'start' });
                updateProgress(pageNumber);
            }
        }

        function getCurrentPage() {
            let closest = {page: 1, offset: Infinity};
            const scrollY = window.scrollY;
            pages.forEach(img => {
                const rect = img.getBoundingClientRect();
                const offset = Math.abs(rect.top);
                const page = parseInt(img.dataset.page) || 1;
                if (offset < closest.offset) {
                    closest = {page, offset};
                }
            });
            return closest.page;
        }

        // Initial load
        const hash = window.location.hash;
        if (hash.startsWith('#page-')) {
            const pageNumber = parseInt(hash.replace('#page-', ''));
            if (!isNaN(pageNumber)) {
                scrollToPage(pageNumber);
            }
        }

        // Update progress on scroll
        window.addEventListener('scroll', () => {
            const currentPage = getCurrentPage();
            updateProgress(currentPage);
        });

        // Keyboard navigation
let scrollInterval = null;
const scrollSpeed = 15; // pixels per frame (adjust for desired speed)
let isMagnified = false;
let magnifiedImg = null;

function getCurrentImageElement() {
    let closest = {page: null, offset: Infinity, element: null};
    pages.forEach(img => {
        const rect = img.getBoundingClientRect();
        const offset = Math.abs(rect.top);
        const page = parseInt(img.dataset.page);
        if (offset < closest.offset) {
            closest = {page, offset, element: img};
        }
    });
    return closest.element;
}

function toggleMagnify(img) {
    console.log(img);
    if (!img) return;
    if (isMagnified) {
        img.classList.remove('magnified');
        isMagnified = false;
        magnifiedImg = null;
    } else {
        img.classList.add('magnified');
        isMagnified = true;
        magnifiedImg = img;
        img.scrollIntoView({ behavior: "smooth", block: "center" });
    }
}

document.querySelectorAll('.comic-container img').forEach(img => {
    img.addEventListener('click', () => {
        if (isMagnified && magnifiedImg === img) {
            toggleMagnify(img);
        } else {
            if (isMagnified && magnifiedImg) {
                toggleMagnify(magnifiedImg);
            }
            toggleMagnify(img);
        }
    });
});


function startScroll(direction) {
    if (scrollInterval) return; // prevent multiple intervals
    scrollInterval = setInterval(() => {
        window.scrollBy(0, direction * scrollSpeed);
    }, 16); // roughly 60fps
}

function stopScroll() {
    if (scrollInterval) {
        clearInterval(scrollInterval);
        scrollInterval = null;
    }
}

document.addEventListener('keydown', (e) => {
    // Comments modal owns all keys while open (except its own text inputs,
    // which the check below already spares). Escape closes it.
    if (window.__commentsOpen) {
        if (e.key === 'Escape' && typeof closeCommentsModal === 'function') closeCommentsModal();
        return;
    }
    if (['INPUT', 'TEXTAREA'].includes(document.activeElement.tagName)) return;
    const key = e.key.toLowerCase();
    const currentPage = getCurrentPage();

    if (e.key === 'ArrowRight' || e.key.toLowerCase() === 'd') {
        // Next page
        if (currentPage < totalPages) {
            scrollToPage(currentPage + 1);
        }
    }

    if (e.key === 'ArrowLeft' || e.key.toLowerCase() === 'a') {
        // Previous page
        if (currentPage > 1) {
            scrollToPage(currentPage - 1);
        }
    }
    if (key === 'w') {
        startScroll(-1);
    }
    if (key === 's') {
        startScroll(1);
    }
    if (key === 'f') {
        const currentImg = getCurrentImageElement();
        if (isMagnified && magnifiedImg) {
            toggleMagnify(magnifiedImg);
        } else {
            toggleMagnify(currentImg);
        }
    }
    const navKeys = ['w', 'a', 's', 'd', 'arrowright', 'arrowleft', 'arrowup', 'arrowdown'];
    if (navKeys.includes(e.key.toLowerCase())) {
        if (isMagnified && magnifiedImg) {
            toggleMagnify(magnifiedImg);
        }
    }

});

document.addEventListener('keyup', (e) => {
    const key = e.key.toLowerCase();
    if (key === 'w' || key === 's') {
        stopScroll();
    }
});

</script>
<script>
(function () {
    // Engagement layer: info modal + comments + likes + collections.
    // Reader keybinds above stay untouched (modal sets window.__commentsOpen).
    const CSRF = '{{ csrf_token() }}';
    const COMIC_ID = '{{ $comic->id }}';
    const AUTH_ID = {{ auth()->check() ? auth()->id() : 'null' }};
    const CAN_MODERATE = {{ (auth()->check() && (int) auth()->user()->admin_level >= 1) ? 'true' : 'false' }};
    const URLS = {
        // App base URL (respects subpath installs like /comic/public).
        assetBase: '{{ url('/') }}',
        defaultAvatar: '{{ Vite::asset('resources/images/default-avatar.svg') }}',
        comments: '{{ route('comments.index', $comic) }}',
        commentBase: '{{ url('/comments') }}',
        like: '{{ route('comics.like', $comic) }}',
        favorite: '{{ route('collections.favorite', $comic) }}',
        mine: '{{ route('collections.mine') }}',
        addComic: '{{ route('collections.addComic', ['collection' => '__CID__', 'comic' => $comic->id]) }}',
        createCollection: '{{ route('collections.store') }}',
    };
    const JSON_HEADERS = { 'X-CSRF-TOKEN': CSRF, 'Accept': 'application/json', 'Content-Type': 'application/json' };

    function esc(text) {
        return String(text ?? '').replace(/[&<>"']/g, (c) => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
        }[c]));
    }
    function fmtDate(iso) {
        try {
            return new Date(iso).toLocaleString();
        } catch (e) {
            return iso;
        }
    }
    async function api(url, method, body) {
        const res = await fetch(url, {
            method,
            headers: JSON_HEADERS,
            body: body === undefined ? null : JSON.stringify(body),
        });
        let data = null;
        try {
            data = await res.json();
        } catch (e) { /* non-JSON error page */ }
        if (!res.ok) {
            const detail = data && data.errors
                ? Object.values(data.errors).flat().join(' ')
                : (data && data.message) || ('HTTP ' + res.status);
            throw new Error(detail);
        }
        return data;
    }

    // ---- Info modal ----
    const modal = document.getElementById('infoModal');
    function openCommentsModal() {
        modal.classList.remove('hidden');
        window.__commentsOpen = true;
        loadComments(1);
    }
    window.closeCommentsModal = function () {
        modal.classList.add('hidden');
        window.__commentsOpen = false;
    };
    document.getElementById('commentsBtn').addEventListener('click', openCommentsModal);
    document.getElementById('commentsFab').addEventListener('click', openCommentsModal);
    document.getElementById('infoModalClose').addEventListener('click', window.closeCommentsModal);
    modal.addEventListener('click', (e) => {
        if (e.target === modal) window.closeCommentsModal();
    });

    // ---- Comments list (paginated) ----
    const listEl = document.getElementById('commentsList');
    const pageEl = document.getElementById('commentsPage');
    let commentPage = 1;
    let commentLastPage = 1;

    function commentNode(comment) {
        const mine = AUTH_ID !== null && comment.user_id === AUTH_ID;
        const canEdit = mine || CAN_MODERATE;
        const name = esc(comment.user ? comment.user.name : 'Usuário removido');
        const lvl = comment.user && comment.user.level ? Number(comment.user.level) : null;
        const badge = comment.user && Array.isArray(comment.user.badges) && comment.user.badges.length
            ? comment.user.badges[0] : null;
        const chips = (lvl && lvl > 1 ? '<span class="lvl-chip">Lv ' + lvl + '</span>' : '') +
            (badge ? ' <span title="' + esc(badge.label || '') + '">' + esc(badge.icon || '') + '</span>' : '');
        const avatar = comment.user && comment.user.avatar_image_path
            ? URLS.assetBase + '/' + comment.user.avatar_image_path.replace(/^\/+/, '')
            : URLS.defaultAvatar;
        const div = document.createElement('div');
        div.className = 'comment-item';
        div.dataset.commentId = comment.id;
        div.innerHTML =
            '<div style="display:flex;gap:10px;">' +
            '<img src="' + esc(avatar) + '" alt="" style="width:44px;height:44px;border-radius:50%;flex-shrink:0;object-fit:cover;">' +
            '<div style="flex:1;min-width:0;">' +
            '<div class="meta"><strong>' + name + '</strong>' + chips + ' · <span title="' + esc(comment.created_at) + '">' + esc(fmtDate(comment.created_at)) + '</span></div>' +
            '<div class="comment-body"></div>' +
            (canEdit ? '<div class="actions"><button type="button" data-act="edit" aria-label="Editar comentário de ' + name + '">Editar</button><button type="button" data-act="delete" aria-label="Excluir comentário de ' + name + '">Excluir</button></div>' : '') +
            '</div></div>';
        div.querySelector('.comment-body').textContent = comment.body;
        if (canEdit) {
            div.querySelector('[data-act="edit"]').addEventListener('click', () => startEdit(div, comment));
            div.querySelector('[data-act="delete"]').addEventListener('click', () => removeComment(div, comment));
        }
        return div;
    }

    function setCounts(total) {
        document.getElementById('headerCommentCount').textContent = total;
        document.getElementById('modalCommentCount').textContent = total;
    }

    async function loadComments(page) {
        listEl.innerHTML = '<p style="color:#999;">Carregando…</p>';
        try {
            const data = await api(URLS.comments + '?page=' + page, 'GET');
            commentPage = data.current_page;
            commentLastPage = data.last_page;
            setCounts(data.total);
            pageEl.textContent = 'Página ' + data.current_page + ' de ' + data.last_page;
            document.getElementById('commentsPrev').disabled = data.current_page <= 1;
            document.getElementById('commentsNext').disabled = data.current_page >= data.last_page;
            listEl.innerHTML = '';
            if (data.data.length === 0) {
                listEl.innerHTML = '<p style="color:#999;">Sem comentários ainda. Seja o primeiro!</p>';
                return;
            }
            data.data.forEach((comment) => listEl.appendChild(commentNode(comment)));
        } catch (e) {
            listEl.innerHTML = '<p style="color:#f87171;">Não foi possível carregar os comentários: ' + esc(e.message) + '</p>';
        }
    }
    document.getElementById('commentsPrev').addEventListener('click', () => {
        if (commentPage > 1) loadComments(commentPage - 1);
    });
    document.getElementById('commentsNext').addEventListener('click', () => {
        if (commentPage < commentLastPage) loadComments(commentPage + 1);
    });

    // ---- Post a comment (Enter sends, Shift+Enter breaks the line) ----
    const box = document.getElementById('commentBox');
    const submitBtn = document.getElementById('commentSubmit');
    async function postComment() {
        const body = box.value.trim();
        if (!body) return;
        submitBtn.disabled = true;
        try {
            await api(URLS.comments, 'POST', { body });
            box.value = '';
            loadComments(1);
        } catch (e) {
            alert('Não foi possível comentar: ' + e.message);
        } finally {
            submitBtn.disabled = false;
        }
    }
    if (submitBtn) {
        submitBtn.addEventListener('click', postComment);
        box.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                postComment();
            }
        });
    }

    // ---- Edit inline ----
    async function startEdit(div, comment) {
        const bodyEl = div.querySelector('.comment-body');
        const original = comment.body;
        bodyEl.innerHTML = '';
        const area = document.createElement('textarea');
        area.rows = 3;
        area.maxLength = 2000;
        area.value = original;
        const save = document.createElement('button');
        save.type = 'button';
        save.className = 'engage-btn';
        save.textContent = 'Salvar';
        const cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'engage-btn';
        cancel.textContent = 'Cancelar';
        bodyEl.append(area, save, cancel);
        cancel.addEventListener('click', () => { bodyEl.textContent = original; });
        save.addEventListener('click', async () => {
            try {
                const updated = await api(URLS.commentBase + '/' + comment.id, 'PUT', { body: area.value });
                comment.body = updated.body;
                bodyEl.textContent = updated.body;
            } catch (e) {
                alert('Could not save: ' + e.message);
            }
        });
    }

    async function removeComment(div, comment) {
        if (!confirm('Excluir este comentário?')) return;
        try {
            await api(URLS.commentBase + '/' + comment.id, 'DELETE');
            div.remove();
            loadComments(commentPage);
        } catch (e) {
            alert('Could not delete: ' + e.message);
        }
    }

    // ---- Like button ----
    const likeBtn = document.getElementById('likeBtn');
    if (likeBtn) {
        likeBtn.addEventListener('click', async () => {
            try {
                const data = await api(URLS.like, 'POST');
                document.getElementById('likeCount').textContent = data.count;
                document.getElementById('likeHeart').textContent = data.liked ? '♥' : '♡';
                likeBtn.classList.toggle('active', !!data.liked);
                if (window.openXpToast) window.openXpToast(data.xp);
            } catch (e) {
                alert('Could not like: ' + e.message);
            }
        });
    }

    // ---- Favorite shortcut ----
    const favBtn = document.getElementById('favBtn');
    if (favBtn) {
        // Initial state comes from the server-rendered collections list.
        favBtn.addEventListener('click', async () => {
            try {
                const data = await api(URLS.favorite, 'POST');
                favBtn.classList.toggle('fav-active', !!data.favorited);
            } catch (e) {
                alert('Could not update favorites: ' + e.message);
            }
        });
    }

    // ---- Collections quick-add dropdown (mine only, server-filtered) ----
    const collectionsBtn = document.getElementById('collectionsBtn');
    const collectionsPanel = document.getElementById('collectionsPanel');
    if (collectionsBtn && collectionsPanel) {
        collectionsBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            collectionsPanel.classList.toggle('hidden');
        });
        document.addEventListener('click', (e) => {
            if (!collectionsPanel.classList.contains('hidden') && !e.target.closest('.dropdown')) {
                collectionsPanel.classList.add('hidden');
            }
        });
        loadCollectionsPanel();
    }
    async function loadCollectionsPanel() {
        try {
            const data = await api(URLS.mine, 'GET');
            const items = data.data || data;
            collectionsPanel.innerHTML = '';
            items.forEach((collection) => {
                const label = document.createElement('label');
                const box = document.createElement('input');
                box.type = 'checkbox';
                box.checked = (collection.comics || []).some((c) => String(c.id) === String(COMIC_ID));
                box.addEventListener('change', () => toggleCollection(collection.id, box.checked, box));
                label.append(box, document.createTextNode(' ' + collection.name));
                collectionsPanel.appendChild(label);
            });
            const form = document.createElement('div');
            form.style.cssText = 'display:flex;gap:6px;padding:6px 8px;';
            const input = document.createElement('input');
            input.placeholder = 'New collection…';
            input.maxLength = 100;
            input.style.cssText = 'flex:1;background:#1a1a1a;color:#fff;border:1px solid #555;border-radius:6px;padding:4px 8px;font-size:0.85em;';
            const add = document.createElement('button');
            add.type = 'button';
            add.className = 'engage-btn';
            add.textContent = '＋';
            add.addEventListener('click', async () => {
                if (!input.value.trim()) return;
                try {
                    const created = await api(URLS.createCollection, 'POST', { name: input.value.trim() });
                    await toggleCollection(created.id, true, null);
                    loadCollectionsPanel();
                } catch (e) {
                    alert('Could not create collection: ' + e.message);
                }
            });
            form.append(input, add);
            collectionsPanel.appendChild(form);
        } catch (e) {
            collectionsPanel.innerHTML = '<p style="padding:8px;font-size:0.85em;">Could not load collections.</p>';
        }
    }
    async function toggleCollection(collectionId, add, box) {
        const base = URLS.addComic.replace('__CID__', collectionId);
        try {
            if (add) {
                await api(base, 'POST');
            } else {
                await api(base, 'DELETE');
            }
        } catch (e) {
            if (box) box.checked = !box.checked;
            alert('Could not update collection: ' + e.message);
        }
    }
})();
</script>
</body>
</html>
