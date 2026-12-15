@extends('layouts.app')
@section('title', 'Meus bounties')
@section('content')
    <div class="mx-auto max-w-4xl space-y-5">
        <h1 class="text-3xl font-bold">Meus bounties</h1>
        @if (session('success')) <p role="status">{{ session('success') }}</p> @endif
        <nav class="flex gap-3"><a class="underline" href="{{ route('member.dashboard') }}">Meu painel</a><a class="underline" href="{{ route('bounties.index') }}">Ver pedidos</a></nav>
        <h2 class="text-xl font-bold">Pedidos criados</h2>
        @forelse ($bounties as $bounty)
            <p><a class="underline" href="{{ route('bounties.show', $bounty) }}">{{ $bounty->title }}</a> · {{ $bounty->statusLabel() }}</p>
        @empty <p>Nenhum pedido criado.</p> @endforelse
        {{ $bounties->withQueryString()->links() }}
        <h2 class="text-xl font-bold">Contribuições</h2>
        @forelse ($contributions as $contribution)
            <p><a class="underline" href="{{ route('bounties.show', $contribution->translation_bounty_id) }}">{{ $contribution->title }}</a>
                · {{ $contribution->points }} pontos · {{ ['reserved' => 'Reservados', 'delivered' => 'Entregues', 'returned' => 'Devolvidos'][$contribution->status] }}</p>
        @empty <p>Nenhuma contribuição.</p> @endforelse
        {{ $contributions->withQueryString()->links() }}
        @if ($cashContributions->total())
            <h2 class="text-xl font-bold">Aportes em reais</h2>
            @foreach ($cashContributions as $payment)
                @php($canRefund = $payment->status === 'refundable' || ($payment->status === 'confirmed' && $payment->bounty_status !== 'approved' && ($payment->bounty_status !== 'open' || now()->gte($payment->deadline))))
                <div class="space-y-2 rounded-xl border border-zinc-800 p-3">
                    <p><a class="underline" href="{{ route('bounties.show', $payment->translation_bounty_id) }}">{{ $payment->title }}</a>
                       · R$ {{ number_format($payment->amount_cents / 100, 2, ',', '.') }}
                       · {{ $canRefund ? 'Disponível para devolução' : ['pending' => 'Aguardando pagamento', 'confirmed' => 'Aporte confirmado', 'refunding' => 'Devolução em andamento', 'refunded' => 'Devolvido'][$payment->status] }}</p>
                    @if ($canRefund || $payment->status === 'refunding')
                        <form method="POST" action="{{ route('bounties.payments.refund', $payment->id) }}">
                            @csrf
                            <button class="btn-outline">{{ $canRefund ? 'Solicitar devolução' : 'Consultar devolução' }}</button>
                        </form>
                    @endif
                </div>
            @endforeach
            {{ $cashContributions->withQueryString()->links() }}
        @endif
        <h2 class="text-xl font-bold">Traduções enviadas</h2>
        @forelse ($submissions as $submission)
            <p><a class="underline" href="{{ route('bounties.submissions.show', $submission) }}">{{ $submission->title }}</a> · {{ $submission->statusLabel() }}</p>
        @empty <p>Nenhuma submissão.</p> @endforelse
        {{ $submissions->withQueryString()->links() }}
    </div>
@endsection
