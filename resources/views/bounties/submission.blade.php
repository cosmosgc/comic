@extends('layouts.app')
@section('title', 'Submissão de tradução')
@section('content')
    <article class="mx-auto max-w-5xl space-y-5">
        <a class="underline" href="{{ route('bounties.show', $submission->bounty) }}">Pedido: {{ $submission->bounty->title }}</a>
        <h1 class="text-3xl font-bold">{{ $submission->title }}</h1>
        <p>{{ $submission->statusLabel() }} · {{ count($submission->pages) }} de {{ $submission->expected_pages }} páginas</p>
        @if ($submission->description) <p>{{ $submission->description }}</p> @endif
        @if (session('success')) <p role="status">{{ session('success') }}</p> @endif
        @if ($errors->any()) <p role="alert">{{ $errors->first() }}</p> @endif
        @foreach ($decisions as $decision)
            <p class="rounded border border-zinc-800 p-3">{{ $decision->created_at }} · {{ $decision->reason }}</p>
        @endforeach
        @if (auth()->user()->admin_level >= 1 && auth()->id() !== $submission->user_id && $submission->status === 'review' && $submission->bounty->status === 'open')
            <form class="grid gap-3 rounded-xl border border-zinc-800 p-4" method="POST" action="{{ route('admin.bounties.decide', $submission) }}">
                @csrf
                <p class="text-sm">Confira a obra original, o idioma, a ordem e a completude das páginas, além das permissões de publicação.</p>
                <label>Decisão <select name="decision" class="block rounded bg-zinc-900 p-2">
                    <option value="changes">Pedir correções</option><option value="rejected">Rejeitar</option><option value="approved">Aprovar e publicar</option>
                </select></label>
                <label>Justificativa <textarea name="reason" required maxlength="2000" class="block w-full rounded bg-zinc-900 p-2"></textarea></label>
                <button class="btn-primary justify-self-start">Registrar decisão</button>
            </form>
        @endif
        @if (config('bounties.enabled') && auth()->id() === $submission->user_id && in_array($submission->status, ['changes', 'rejected', 'draft'], true) && $submission->bounty->acceptsSubmissions())
            <a class="btn-outline" href="{{ route('bounties.upload', $submission->bounty) }}">Enviar nova versão</a>
        @endif
        <ul class="grid gap-3 sm:grid-cols-2">
            @foreach ($submission->pages as $page)
                <li><img loading="lazy" class="w-full rounded" src="{{ route('bounties.submissions.page', [$submission, $loop->iteration]) }}" alt="Página {{ $loop->iteration }}"></li>
            @endforeach
        </ul>
    </article>
@endsection
