@extends('layouts.admin-layout')
@section('title', 'Bounties')
@section('page-title', 'Bounties de tradução')
@section('content')
    <div class="admin-card">
        <div class="admin-card-body space-y-3">
            <a class="admin-btn admin-btn-secondary" href="{{ route('admin.cash.settings') }}">Taxas da carteira {{ config('cash.name') }}</a>
            <a class="admin-btn admin-btn-secondary" href="{{ route('admin.cash.report') }}">Operações da carteira</a>
            <h2 class="text-xl font-bold">Traduções em revisão</h2>
            @forelse ($submissions as $submission)
                <p><a class="underline" href="{{ route('bounties.submissions.show', $submission) }}">{{ $submission->title }}</a> · {{ $submission->bounty->title }}</p>
            @empty <p>Nenhuma tradução em revisão.</p> @endforelse
            {{ $submissions->withQueryString()->links() }}
        </div>
    </div>
    <div class="admin-card mt-5">
        <div class="admin-card-body space-y-3">
            <h2 class="text-xl font-bold">Pedidos abertos</h2>
            <form method="POST" action="{{ route('admin.bounties.expire') }}">
                @csrf
                <button class="admin-btn admin-btn-secondary">Encerrar pedidos vencidos elegíveis</button>
            </form>
            @if (session('success')) <p role="status">{{ session('success') }}</p> @endif
            @if ($errors->any()) <p role="alert">{{ $errors->first() }}</p> @endif
            @foreach ($bounties as $bounty)
                <div class="space-y-2 rounded border border-zinc-500 p-3">
                    <a class="underline" href="{{ route('bounties.show', $bounty) }}">{{ $bounty->title }}</a> · {{ $bounty->rewardLabel() }}
                    <form method="POST" action="{{ route('admin.bounties.cancel', $bounty) }}" class="flex flex-wrap items-end gap-2">
                        @csrf
                        <label>Motivo do cancelamento <input name="reason" required maxlength="2000" class="admin-input block"></label>
                        <button class="admin-btn admin-btn-secondary">Cancelar e devolver pontos</button>
                    </form>
                    <details>
                        <summary>Corrigir referência do original</summary>
                        <form method="POST" action="{{ route('admin.bounties.reference', $bounty) }}" class="grid gap-2">
                            @csrf
                            @method('PATCH')
                            <label>Fonte <select name="source" class="admin-input"><option value="ehentai">E-Hentai</option><option value="other">Outro site</option></select></label>
                            <label>URL pública <input type="url" name="source_url" required maxlength="2000" class="admin-input"></label>
                            <label>Justificativa <input name="reason" required maxlength="2000" class="admin-input"></label>
                            <label><input type="checkbox" name="same_work" required> Confirmo que o link é da mesma obra.</label>
                            <button class="admin-btn admin-btn-secondary justify-self-start">Salvar referência</button>
                        </form>
                    </details>
                </div>
            @endforeach
            {{ $bounties->withQueryString()->links() }}
        </div>
    </div>
    <div class="admin-card mt-5">
        <div class="admin-card-body space-y-3">
            <h2 class="text-xl font-bold">Pedidos concluídos ou encerrados</h2>
            @forelse ($closedBounties as $bounty)
                <p><a class="underline" href="{{ route('bounties.show', $bounty) }}">{{ $bounty->title }}</a> · {{ $bounty->statusLabel() }}
                    · {{ $bounty->rewardLabel() }} · {{ $bounty->rewardStatusLabel() }}</p>
                @if ($bounty->reward_status === 'payout_pending')
                    <form method="POST" action="{{ route('admin.bounties.payout', $bounty) }}">
                        @csrf
                        <button class="admin-btn admin-btn-secondary">Consultar ou tentar repasse novamente</button>
                    </form>
                @endif
            @empty <p>Nenhum pedido encerrado.</p> @endforelse
            {{ $closedBounties->withQueryString()->links() }}
        </div>
    </div>
@endsection
