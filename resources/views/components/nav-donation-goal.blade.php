@isset($donationGoal)
    @php
        $raised = $donationCurrencySymbol.' '.number_format($donationRaised / 100, 2, ',', '.');
        $goal = $donationCurrencySymbol.' '.number_format($donationGoal / 100, 2, ',', '.');
    @endphp
    <div class="hidden w-40 shrink-0 px-1 text-xs lg:grid xl:w-48" data-donation-goal
         title="Soma de apoios avulsos, Premium e gorjetas confirmados no mês">
        <div class="flex items-center justify-between gap-2">
            <span class="font-semibold text-zinc-100">Meta mensal</span>
            @if ($canDonate)
                <a href="{{ route('premium.index') }}#apoio-avulso" class="font-semibold text-emerald-300 hover:underline">Doar</a>
            @endif
        </div>
        <progress value="{{ min($donationRaised, $donationGoal) }}" max="{{ $donationGoal }}"
                  aria-label="Meta mensal de apoio à comunidade" aria-valuetext="{{ $raised }} de {{ $goal }}"
                  class="my-1 h-1.5 w-full appearance-none overflow-hidden rounded-full bg-zinc-700 [&::-webkit-progress-bar]:bg-zinc-700 [&::-webkit-progress-value]:bg-emerald-400 [&::-moz-progress-bar]:bg-emerald-400">
        </progress>
        <span class="text-center text-[10px] text-zinc-300 tabular-nums">{{ $raised }} / {{ $goal }}</span>
    </div>
@endisset
