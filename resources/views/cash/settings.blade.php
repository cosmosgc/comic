@extends('layouts.admin-layout')
@section('title', 'Taxas da carteira '.config('cash.name'))
@section('page-title', 'Taxas da carteira '.config('cash.name'))
@section('content')
    <a class="admin-btn admin-btn-secondary mb-4" href="{{ route('admin.cash.report') }}">Ver operações da carteira</a>
    <form method="POST" action="{{ route('admin.cash.update') }}" class="admin-card max-w-3xl">
        @csrf
        <div class="admin-card-body space-y-4">
            @if (session('success')) <p role="status">{{ session('success') }}</p> @endif
            @if ($errors->any()) <p role="alert">{{ $errors->first() }}</p> @endif
            <p>{{ $gateway ? 'Há um provedor configurado para este ambiente.' : 'Sem provedor compatível neste ambiente. Recargas e saques indisponíveis.' }}</p>
            <label>Cotação inicial (centavos de BRL por 1 {{ config('cash.name') }})
                <input name="cents_per_cash" type="number" min="1" max="10000" value="{{ old('cents_per_cash', $rates['cents_per_cash'] ?? null) }}" @readonly($rates !== null) required class="admin-input block">
            </label>
            <p class="text-sm">A cotação fica fixa após salvar. As taxas podem ser alteradas para novas operações. 100 pontos-base = 1%.</p>
            @foreach (['topup' => 'Recarga', 'withdrawal' => 'Saque'] as $kind => $label)
                <fieldset class="grid gap-3 rounded border border-zinc-500 p-3 sm:grid-cols-2">
                    <legend class="px-2 font-semibold">{{ $label }}</legend>
                    @foreach (['provider' => 'Provedor', 'site' => 'Site'] as $party => $name)
                        @if ($kind === 'topup' && $party === 'site')
                            <p class="text-sm">Comissão do site na recarga: <strong>{{ \App\Services\CashWallet::TOPUP_SITE_BPS / 100 }}%</strong>, sem taxa fixa.</p>
                            @continue
                        @endif
                        @foreach (['bps' => ['percentual em pontos-base', 10000], 'fixed' => ['fixo em centavos', 100000]] as $suffix => [$description, $max])
                            @php($field = $party.'_'.$kind.'_'.$suffix)
                            <label>{{ $name }}: {{ $description }}
                                <input name="{{ $field }}" type="number" min="0" max="{{ $max }}" value="{{ old($field, $rates[$field] ?? null) }}" required class="admin-input block w-full">
                            </label>
                        @endforeach
                    @endforeach
                </fieldset>
            @endforeach
            <button class="admin-btn admin-btn-primary">Salvar taxas</button>
        </div>
    </form>
@endsection
