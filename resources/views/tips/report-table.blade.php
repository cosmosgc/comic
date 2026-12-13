<div class="overflow-x-auto">
    <table class="w-full text-left text-sm">
        <caption class="sr-only">Gorjetas confirmadas no mês selecionado</caption>
        <thead class="border-b border-zinc-300 dark:border-zinc-700">
            <tr>
                <th scope="col" class="p-2">Pagamento (UTC)</th>
                @if ($showCreator)
                    <th scope="col" class="p-2">Criador</th>
                @endif
                <th scope="col" class="p-2">Quem enviou</th>
                <th scope="col" class="p-2">Valor bruto</th>
                <th scope="col" class="p-2">Tarifa Stripe</th>
                <th scope="col" class="p-2">Comissão</th>
                <th scope="col" class="p-2">Líquido inicial</th>
                <th scope="col" class="p-2">Estorno / contestação</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-zinc-300 dark:divide-zinc-800">
            @forelse ($tips as $tip)
                <tr>
                    <td class="whitespace-nowrap p-2">{{ $tip->paid_at }}</td>
                    @if ($showCreator)
                        <td class="p-2">{{ $tip->creator_name ?? 'Conta removida' }}</td>
                    @endif
                    <td class="p-2">{{ $tip->payer_name }}</td>
                    @foreach ([$tip->amount_cents, $tip->stripe_fee_cents, $tip->commission_cents, $tip->creator_net_cents] as $value)
                        <td class="whitespace-nowrap p-2 tabular-nums">{{ $value === null ? '—' : 'R$ '.number_format($value / 100, 2, ',', '.') }}</td>
                    @endforeach
                    <td class="p-2">
                        @if ($tip->refunded_cents > 0)
                            <p>Estorno: R$ {{ number_format($tip->refunded_cents / 100, 2, ',', '.') }}</p>
                        @endif
                        @if ($tip->commission_refunded_cents > 0)
                            <p>Comissão devolvida: R$ {{ number_format($tip->commission_refunded_cents / 100, 2, ',', '.') }}</p>
                        @endif
                        @if ($tip->dispute_status)
                            <p>Contestação {{ $tip->dispute_status }}
                                @if ($tip->disputed_cents > 0)
                                    · R$ {{ number_format($tip->disputed_cents / 100, 2, ',', '.') }}
                                @endif
                            </p>
                        @endif
                        @if (! $tip->refunded_cents && ! $tip->commission_refunded_cents && ! $tip->dispute_status) — @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="{{ $showCreator ? 8 : 7 }}" class="p-3">Nenhuma gorjeta confirmada neste mês.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@if ($tips->hasPages())
    <div class="mt-4">{{ $tips->links() }}</div>
@endif
