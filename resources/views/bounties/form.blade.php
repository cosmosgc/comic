@extends('layouts.app')
@section('title', $bounty->exists ? 'Editar bounty' : 'Pedir tradução')
@section('content')
    <form id="bounty-form" method="POST" action="{{ $bounty->exists ? route('bounties.update', $bounty) : route('bounties.store') }}"
          enctype="multipart/form-data" class="mx-auto grid max-w-2xl gap-4">
        @csrf
        @if ($bounty->exists) @method('PATCH') @endif
        <h1 class="text-3xl font-bold">{{ $bounty->exists ? 'Editar bounty' : 'Pedir tradução' }}</h1>
        @if ($errors->any())
            <ul class="text-rose-300">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        @endif
        @if (! $bounty->exists && ($quoteGateways ?? []) !== [])
            <label>Tipo de recompensa
                <select name="reward_type" class="block w-full rounded bg-zinc-900 p-2">
                    <option value="points" @selected(old('reward_type') === 'points')>Pontos</option>
                    <option value="cash" @selected(old('reward_type') === 'cash')>{{ config('cash.name') }} da carteira</option>
                </select>
            </label>
            @if (count($quoteGateways) > 1)
                <label>Conta para recompensas em {{ config('cash.name') }}
                    <select name="wallet_gateway" class="block w-full rounded bg-zinc-900 p-2">
                        @foreach ($quoteGateways as $identity)
                            <option value="{{ $identity }}" @selected(old('wallet_gateway', $defaultGateway) === $identity)>{{ $identity }}</option>
                        @endforeach
                    </select>
                </label>
            @else
                <input type="hidden" name="wallet_gateway" value="{{ $quoteGateways[0] }}">
            @endif
        @elseif ($bounty->exists)
            <p>Recompensa: {{ $bounty->rewardLabel() }}</p>
        @endif
        @if ($lockedTerms ?? false)
            <p>O original, os idiomas, o escopo e o prazo estão bloqueados após a primeira contribuição.</p>
        @endif
        <label>Fonte
            <select @if ($lockedTerms ?? false) id="locked-source" disabled @else name="source" @endif class="block w-full rounded bg-zinc-900 p-2">
                <option value="ehentai" @selected(old('source', $bounty->source) === 'ehentai')>E-Hentai</option>
                <option value="other" @selected(old('source', $bounty->source) === 'other')>Outro site</option>
            </select>
        </label>
        @if ($lockedTerms ?? false)
            <input type="hidden" name="source" value="{{ $bounty->source }}">
        @endif
        <label>Link original <input type="url" name="source_url" required maxlength="2000" @readonly($lockedTerms ?? false) value="{{ old('source_url', $bounty->source_url) }}" class="block w-full rounded bg-zinc-900 p-2"></label>
        <div>
            <button type="button" id="bounty-preview" class="btn-outline">Buscar prévia</button>
            <p id="bounty-preview-status" role="status" class="mt-2 text-sm"></p>
        </div>
        <label>Título <input name="title" required maxlength="255" value="{{ old('title', $bounty->title) }}" class="block w-full rounded bg-zinc-900 p-2"></label>
        <label>Tags (separadas por vírgulas) <input name="tags" maxlength="1500" value="{{ old('tags', $bounty->tags) }}" class="block w-full rounded bg-zinc-900 p-2"></label>
        <label>Idioma de origem <input name="source_language" required maxlength="40" @readonly($lockedTerms ?? false) value="{{ old('source_language', $bounty->source_language) }}" class="block w-full rounded bg-zinc-900 p-2"></label>
        <label>Idioma de destino <input name="target_language" required maxlength="40" @readonly($lockedTerms ?? false) value="{{ old('target_language', $bounty->target_language ?: 'PT-BR') }}" class="block w-full rounded bg-zinc-900 p-2"></label>
        <label>Escopo <textarea name="scope" required maxlength="5000" rows="4" @readonly($lockedTerms ?? false) class="block w-full rounded bg-zinc-900 p-2">{{ old('scope', $bounty->scope) }}</textarea></label>
        <label>Prazo <input type="datetime-local" name="deadline" required @readonly($lockedTerms ?? false) value="{{ old('deadline', $bounty->deadline?->format('Y-m-d\TH:i')) }}" class="block w-full rounded bg-zinc-900 p-2"></label>
        <input type="hidden" name="thumbnail_token">
        <fieldset class="space-y-4 rounded-xl border border-zinc-700 bg-zinc-900 p-4">
            <legend class="px-2 font-semibold">Miniatura do bounty</legend>
            <img id="bounty-thumbnail" alt="Prévia da miniatura do comic" @if ($bounty->thumbnail) src="{{ asset($bounty->thumbnail) }}" @else hidden @endif class="max-h-56 rounded">
            <div class="space-y-2">
                <div class="bounty-thumbnail-picker">
                    <input id="bounty-thumbnail-file" type="file" name="thumbnail" accept="image/jpeg,image/png,image/gif,image/webp"
                           aria-describedby="bounty-thumbnail-help" class="sr-only">
                    <label for="bounty-thumbnail-file" class="btn-primary cursor-pointer">
                        <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 16V4m-5 5 5-5 5 5M4 16v4h16v-4"/>
                        </svg>
                        Enviar miniatura
                    </label>
                </div>
                <p id="bounty-thumbnail-filename" class="break-all text-sm text-zinc-300" role="status">Nenhum arquivo selecionado.</p>
                <p id="bounty-thumbnail-help" class="text-sm text-zinc-400">JPG, PNG, GIF ou WebP de até 5 MB. Clique em Salvar pedido para aplicar a imagem.</p>
            </div>
            <label>Outras opções de miniatura
                <select name="thumbnail_action" class="block w-full rounded bg-zinc-900 p-2">
                    <option value="keep">Manter a miniatura atual (se houver)</option>
                    <option value="preview" disabled>Usar a miniatura sugerida</option>
                    <option value="remove">Remover miniatura</option>
                </select>
            </label>
        </fieldset>
        <button class="btn-primary">Salvar pedido</button>
    </form>
@endsection
@push('styles')
    <style>
        .bounty-thumbnail-picker input:focus-visible + label {
            outline: 2px solid #a5b4fc;
            outline-offset: 3px;
        }
    </style>
@endpush
@push('scripts')
    <script>
        (() => {
            const form = document.getElementById('bounty-form');
            const status = document.getElementById('bounty-preview-status');
            const image = document.getElementById('bounty-thumbnail');
            const filename = document.getElementById('bounty-thumbnail-filename');
            const action = form.elements.thumbnail_action;
            const external = action.querySelector('option[value="preview"]');
            const button = document.getElementById('bounty-preview');
            const original = image.getAttribute('src');
            let suggested = null;
            let uploaded = null;
            let requestId = 0;
            const render = () => {
                const url = uploaded || (action.value === 'preview' ? suggested : action.value === 'keep' ? original : null);
                image.hidden = !url;
                if (url) image.src = url;
                else image.removeAttribute('src');
            };
            const search = async () => {
                const url = form.elements.source_url.value.trim();
                const source = form.elements.source.value;
                if (!url) return;
                const current = ++requestId;
                status.textContent = 'Buscando prévia…';
                try {
                    const result = await fetch(@js(route('bounties.preview')), {
                        method: 'POST',
                        headers: {'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': form.elements._token.value},
                        body: JSON.stringify({source, source_url: url}),
                    });
                    if (!result.ok) throw new Error();
                    const data = await result.json();
                    if (current !== requestId) return;
                    if (data.title && !form.elements.title.value) form.elements.title.value = data.title;
                    if (data.tags.length && !form.elements.tags.value) form.elements.tags.value = data.tags.join(', ');
                    suggested = data.image;
                    external.disabled = !suggested;
                    form.elements.thumbnail_token.value = data.token || '';
                    if (suggested && !uploaded) {
                        image.src = suggested;
                        image.hidden = false;
                    }
                    status.textContent = suggested
                        ? 'Confira a imagem. Se quiser usá-la, selecione “Usar a miniatura sugerida”.'
                        : 'Sem miniatura disponível. Você pode enviar uma imagem ou continuar sem ela.';
                } catch {
                    if (current === requestId) status.textContent = 'Não foi possível buscar a prévia. Você pode continuar manualmente.';
                }
            };
            form.elements.source_url.addEventListener('change', () => {
                ++requestId;
                external.disabled = true;
                suggested = null;
                form.elements.thumbnail_token.value = '';
                action.value = 'keep';
                render();
                if (form.elements.source.value === 'ehentai') search();
            });
            form.elements.source.addEventListener('change', () => {
                form.elements.source_url.dispatchEvent(new Event('change'));
            });
            action.addEventListener('change', render);
            form.elements.thumbnail.addEventListener('change', event => {
                if (uploaded) URL.revokeObjectURL(uploaded);
                const file = event.target.files[0];
                uploaded = file ? URL.createObjectURL(file) : null;
                filename.textContent = file ? file.name : 'Nenhum arquivo selecionado.';
                render();
            });
            button.addEventListener('click', search);
        })();
    </script>
@endpush
