@props(['compact' => false])

<span {{ $attributes->class([
    'inline-flex w-fit shrink-0 items-center justify-center gap-1.5 rounded-full border border-amber-200/40 bg-linear-to-br from-amber-200 via-amber-300 to-orange-400 font-extrabold tracking-wide text-amber-950 shadow-sm shadow-orange-950/60',
    'size-5' => $compact,
    'px-2.5 py-1 text-[11px]' => ! $compact,
]) }} title="Apoiador premium">
    <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"
         stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M12 2l3 7 7 3-7 3-3 7-3-7-7-3 7-3 3-7Z"/>
    </svg>
    <span @class(['sr-only' => $compact])>{{ $compact ? 'Apoiador premium' : 'Premium' }}</span>
</span>
