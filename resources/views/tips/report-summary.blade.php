<dl class="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4" aria-label="Totais do mês">
    @foreach ([
        'Gorjetas confirmadas' => $totals->total,
        'Valor bruto' => $totals->gross ?? 0,
        'Líquido inicial registrado' => $totals->initial_net,
        'Tarifa Stripe registrada' => $totals->stripe_fee,
        'Comissão registrada' => $totals->commission,
        'Comissão devolvida' => $totals->commission_returned ?? 0,
        'Estornos confirmados' => $totals->refunded ?? 0,
        'Contestações em análise ou perdidas' => $totals->disputed ?? 0,
    ] as $label => $value)
        <div class="rounded-lg border border-zinc-300 p-3 dark:border-zinc-700">
            <dt class="text-sm">{{ $label }}</dt>
            <dd class="mt-1 font-semibold tabular-nums">
                @if ($loop->first)
                    {{ number_format($value, 0, ',', '.') }}
                @elseif ($value !== null)
                    R$ {{ number_format($value / 100, 2, ',', '.') }}
                @else
                    —
                @endif
            </dd>
        </div>
    @endforeach
</dl>
<p class="mb-4 text-sm opacity-75">O líquido inicial não desconta estornos e contestações posteriores e não representa o saldo disponível para repasse.
    @if ($totals->net_count < $totals->total)
        A Stripe ainda não informou o líquido de todas as gorjetas deste mês.
    @endif
</p>
