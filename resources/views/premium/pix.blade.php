@extends('layouts.app')

@section('title', 'Pagamento por Pix')

@section('content')
    <section class="mx-auto max-w-xl space-y-4 rounded-2xl border border-zinc-800 bg-zinc-900 p-6">
        <h1 class="text-2xl font-bold">
            @if (isset(\App\Services\PushinPayPremium::DURATIONS[$payment->offer]))
                {{ \App\Services\PushinPayPremium::DURATIONS[$payment->offer] }} dias de Premium por Pix
            @elseif (str_starts_with($payment->offer, 'gift:'))
                Presente Premium de {{ (int) substr($payment->offer, 5) }} mês(es) por Pix
            @else
                Apoio avulso por Pix
            @endif
        </h1>
        <p>R$ {{ number_format($payment->amount_cents / 100, 2, ',', '.') }} · Pagamento único, sem renovação automática.</p>
        <p class="text-sm text-zinc-400">A PushinPay atua exclusivamente como processadora de pagamentos. A entrega, o suporte e o conteúdo são responsabilidade do site.</p>

        @if ($payment->status === 'pending')
            <p>Escaneie o QR Code ou use o código no app do seu banco.</p>
            <img class="h-48 w-48 rounded-lg bg-white p-2" src="{{ $payment->qr_image }}" alt="QR Code para pagamento via Pix">
            <label class="block text-sm">
                Pix copia e cola
                <textarea class="mt-2 block w-full rounded-lg border border-zinc-700 bg-zinc-950 p-3" rows="3" readonly>{{ $payment->qr_code }}</textarea>
            </label>
            <p class="text-sm text-zinc-400">Já pagou? A confirmação é automática. Se ainda estiver aguardando, consulte o pagamento novamente após um minuto.</p>
        @elseif ($payment->status === 'paid')
            <p role="status">Pagamento confirmado.</p>
            @if (str_starts_with($payment->offer, 'gift:'))
                <a class="text-sm underline" href="{{ route('premium.index') }}#resgatar">Ver código do meu presente</a>
            @endif
        @elseif ($payment->status === 'refunded')
            <p role="status">Este pagamento foi estornado.</p>
        @else
            <p role="status">Este código Pix expirou. Se você não pagou, volte para gerar outro.</p>
        @endif

        @if ($payment->status !== 'refunded')
            <form method="POST" action="{{ route('premium.pix.refresh', $payment->id) }}">
                @csrf
                <button class="btn-outline">Consultar pagamento</button>
            </form>
        @endif
        <a class="text-sm underline" href="{{ route('premium.index') }}">Voltar ao Premium</a>
    </section>
@endsection
