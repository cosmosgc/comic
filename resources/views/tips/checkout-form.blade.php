<form method="POST" action="{{ route('tips.store', $creator) }}" class="rounded-xl border border-zinc-800 p-4">
    @csrf
    <input type="hidden" name="attempt" value="{{ \Illuminate\Support\Str::uuid() }}">
    @if ($custom)
        <input type="hidden" name="custom_amount" value="{{ number_format($quote['amount'] / 100, 2, ',', '') }}">
    @else
        <input type="hidden" name="amount" value="{{ $quote['amount'] }}">
    @endif
    <input type="hidden" name="commission" value="{{ $quote['commission'] }}">
    <input type="hidden" name="estimated_fee" value="{{ $quote['estimated_fee'] }}">
    <p class="text-sm text-zinc-300">Comissão do site: R$ {{ number_format($quote['commission'] / 100, 2, ',', '.') }}.
        Tarifa Stripe estimada: R$ {{ number_format($quote['estimated_fee'] / 100, 2, ',', '.') }}.</p>
    @if ($isGuest)
        <label class="mt-3 block text-sm">
            Nome de exibição (opcional, visível para o criador e a administração)
            @php($guestName = old('guest_name'))
            <input name="guest_name" maxlength="80" autocomplete="off" value="{{ is_string($guestName) ? $guestName : '' }}"
                   class="mt-1 block w-full rounded-lg border border-zinc-700 bg-zinc-950 px-3 py-2">
        </label>
    @endif
    <button type="submit" class="btn-outline mt-3">Continuar para pagar R$ {{ number_format($quote['amount'] / 100, 2, ',', '.') }}</button>
</form>
