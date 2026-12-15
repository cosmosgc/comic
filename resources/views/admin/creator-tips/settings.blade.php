@extends('layouts.admin-layout')

@section('title', 'Configurações de gorjetas')
@section('page-title', 'Configurações de gorjetas')

@section('content')
    <a href="{{ route('admin.creator-tips.report') }}" class="admin-btn admin-btn-secondary mb-4">Relatório geral de gorjetas</a>
    @if (session('success'))
        <div class="admin-alert admin-alert-success mb-4">{{ session('success') }}</div>
    @endif
    @if ($errors->any())
        <div class="admin-alert admin-alert-danger mb-4">
            <ul class="list-disc pl-5">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if (config('stripe_connect.paused'))
        <p class="mb-4">Novas gorjetas estão pausadas no servidor. Os relatórios e a conciliação continuam disponíveis.</p>
    @elseif (! config('services.stripe.enabled'))
        <p class="mb-4">Novas gorjetas pela Stripe estão desativadas. Para habilitá-las, defina <code>STRIPE_ENABLED=true</code> no ambiente do servidor.</p>
    @endif

    <div class="mb-5 grid max-w-5xl gap-4 md:grid-cols-2">
        @foreach ($environments as $environment => $status)
            @php
                $live = $environment === 'live';
            @endphp
            <section class="admin-card">
                <div class="admin-card-body space-y-2 text-sm">
                    <h2 class="text-lg font-semibold">{{ $live ? 'Produção (live)' : 'Sandbox' }}</h2>
                    <p>Chave da API: <strong>{{ $status['api'] ? 'configurada' : 'pendente' }}</strong></p>
                    <p>Webhook de contas conectadas: <strong>{{ $status['connected'] ? 'configurado' : 'pendente' }}</strong></p>
                    <code class="block break-all text-xs">{{ route($live ? 'stripe.connect.live.webhook' : 'stripe.connect.webhook') }}</code>
                    <p>Webhook de comissões: <strong>{{ $status['platform'] ? 'configurado' : 'pendente' }}</strong></p>
                    <code class="block break-all text-xs">{{ route($live ? 'stripe.connect.live.platform.webhook' : 'stripe.connect.platform.webhook') }}</code>
                    <p>Último evento registrado: {{ $status['latest'] ?? 'nenhum' }}</p>
                    <p>Último evento de repasse:
                        @if ($status['payout'])
                            {{ $status['payout']->type === 'payout.paid' ? 'Pago' : 'Falhou' }} · {{ $status['payout']->received_at }}
                        @else
                            nenhum
                        @endif
                    </p>
                </div>
            </section>
        @endforeach
    </div>

    @php
        $liveConfigured = $environments['live']['api'] && $environments['live']['connected'] && $environments['live']['platform'];
        $liveActive = $values['stripe_connect.livemode'] && $values['stripe_connect.enabled'];
        $liveConfirmed = (bool) old('confirm_live');
        $canSelectLive = $liveActive || ($liveConfigured && $liveConfirmed);
        $selected = old('environment', $values['stripe_connect.livemode'] ? 'live' : 'sandbox');
        $selected = $canSelectLive && $selected === 'live' ? 'live' : 'sandbox';
    @endphp
    <form method="POST" action="{{ route('admin.creator-tips.update') }}" class="admin-card max-w-5xl"
          x-data="{ environment: @js($selected), liveConfirmed: @js($liveConfirmed), liveConfigured: @js($liveConfigured), liveActive: @js($liveActive) }">
        @csrf
        <div class="admin-card-body space-y-5">
            <div>
                <input type="hidden" name="enabled" value="0">
                <label class="admin-check">
                    <input type="checkbox" name="enabled" value="1" @checked(old('enabled', $values['stripe_connect.enabled']))>
                    Oferecer gorjetas
                </label>
                <p class="mt-1 text-xs opacity-70">Desligar bloqueia novos checkouts. Os webhooks continuam processando cobranças anteriores.</p>
            </div>
            <div>
                <label class="admin-label" for="environment">Ambiente do checkout</label>
                <select id="environment" name="environment" class="admin-input w-full" x-model="environment">
                    <option value="sandbox" @selected($selected === 'sandbox')>Sandbox — somente administradores no site publicado</option>
                    <option value="live" @selected($selected === 'live') @disabled(! $canSelectLive)
                            x-bind:disabled="!liveActive && !(liveConfigured && liveConfirmed)">Produção — cobranças reais em BRL</option>
                </select>
                <label class="admin-check mt-3">
                    <input type="checkbox" name="confirm_live" value="1" @checked($liveConfirmed) @disabled(! $liveConfigured)
                           x-model="liveConfirmed" x-effect="if (!liveActive && !(liveConfigured && liveConfirmed)) environment = 'sandbox'">
                    Declaro, como operador, que revisei o registro fiscal interno, considero o site elegível e autorizo cobranças reais.
                </label>
                <p class="mt-1 text-xs opacity-70">
                    @if ($liveActive)
                        Produção ativa. Novos checkouts de gorjeta podem realizar cobranças reais.
                    @elseif ($liveConfigured)
                        Produção fica indisponível até essa confirmação.
                    @else
                        Produção indisponível: configure a chave live e os dois segredos de webhook no servidor.
                    @endif
                </p>
            </div>
            <fieldset>
                <legend class="admin-label">Valores oferecidos, em reais</legend>
                <div class="grid gap-3 sm:grid-cols-3">
                    @foreach ($amounts as $index => $amount)
                        <label>
                            <span class="block text-sm">Opção {{ $index + 1 }}</span>
                            <input type="text" inputmode="decimal" name="amounts[{{ $index }}]" class="admin-input w-full" required
                                   value="{{ old('amounts.'.$index, number_format($amount / 100, 2, ',', '')) }}">
                        </label>
                    @endforeach
                </div>
                <p class="mt-1 text-xs opacity-70">Três valores em ordem crescente, de R$ 5,00 a R$ 500,00.</p>
            </fieldset>
            <div class="grid gap-3 sm:grid-cols-3">
                @foreach ([
                    'commission' => ['Comissão (%)', 'commission_bps'],
                    'estimated_fee_percent' => ['Tarifa Stripe estimada (%)', 'estimated_fee_bps'],
                    'estimated_fee_fixed' => ['Parcela fixa estimada (R$)', 'estimated_fee_fixed_cents'],
                ] as $field => [$label, $key])
                    <div>
                        <label class="admin-label" for="{{ $field }}">{{ $label }}</label>
                        <input id="{{ $field }}" name="{{ $field }}" type="text" inputmode="decimal" class="admin-input w-full" required
                               value="{{ old($field, number_format($values['stripe_connect.'.$key] / 100, 2, ',', '')) }}">
                    </div>
                @endforeach
            </div>
            <p class="text-xs opacity-70">A comissão aceita de 0,10% a 30%. A estimativa é informativa: a Stripe determina a tarifa efetiva. Alterações valem para novos checkouts.</p>
            <div>
                <label class="admin-label" for="fiscal_note">Nota para o registro fiscal interno</label>
                <textarea id="fiscal_note" name="fiscal_note" maxlength="1200" rows="4" class="admin-input w-full">{{ old('fiscal_note') }}</textarea>
                <p class="mt-1 text-xs opacity-70">Obrigatória ao ativar produção. Registre a situação e as pendências, sem informar CPF ou dados bancários. A declaração é do operador: não é nota fiscal, parecer contábil nem aprovação da Stripe.</p>
            </div>
        </div>
        <div class="admin-card-body border-t border-zinc-200 dark:border-zinc-800">
            <button type="submit" class="admin-btn admin-btn-primary">Salvar configurações</button>
        </div>
    </form>
    <section class="admin-card mt-5 max-w-5xl" aria-labelledby="registro-fiscal">
        <div class="admin-card-body space-y-4">
            <h2 id="registro-fiscal" class="text-lg font-semibold">Registro fiscal interno</h2>
            <p class="text-sm">As mudanças registram o administrador, a data, a configuração aplicada e a nota informada. O CSV é um relatório de conciliação dos pagamentos confirmados no mês, com o estado atual das reversões. Repasses bancários devem ser conciliados com os extratos da Stripe.</p>
            <form method="GET" action="{{ route('admin.creator-tips.export') }}" class="flex flex-wrap items-end gap-3">
                <label>
                    <span class="admin-label">Ambiente do relatório</span>
                    <select name="environment" class="admin-input">
                        <option value="live" @selected($values['stripe_connect.livemode'])>Produção</option>
                        <option value="sandbox" @selected(! $values['stripe_connect.livemode'])>Sandbox</option>
                    </select>
                </label>
                <label>
                    <span class="admin-label">Mês do pagamento (UTC)</span>
                    <input name="month" type="month" value="{{ $currentMonth }}" class="admin-input" required>
                </label>
                <button type="submit" class="admin-btn admin-btn-secondary">Baixar relatório CSV</button>
            </form>
            <h3 class="font-semibold">Últimos registros</h3>
            <ul class="space-y-2 text-sm">
                @forelse ($auditEntries as $entry)
                    <li class="rounded-lg border border-zinc-200 p-3 dark:border-zinc-800">
                        <p>{{ $entry->created_at }} · Administrador {{ $entry->actor_id ? '#'.$entry->actor_id : 'removido' }}
                            · {{ $entry->settings['livemode'] ? 'Produção' : 'Sandbox' }} · {{ $entry->settings['enabled'] ? 'Oferta ligada' : 'Oferta pausada' }}</p>
                        <p>Comissão: {{ number_format($entry->settings['commission_bps'] / 100, 2, ',', '.') }}%
                            @if ($entry->confirmed_by_operator) · Ativação declarada pelo operador @endif
                        </p>
                        @if ($entry->note)
                            <p class="whitespace-pre-wrap break-words">{{ $entry->note }}</p>
                        @endif
                    </li>
                @empty
                    <li>Nenhuma mudança registrada desde a criação deste histórico.</li>
                @endforelse
            </ul>
        </div>
    </section>
    <section class="admin-card mt-5 max-w-5xl" aria-labelledby="opcoes-fixas">
        <div class="admin-card-body space-y-3">
            <h2 id="opcoes-fixas" class="text-lg font-semibold">Opções que não podem ser alteradas pelo painel</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                @foreach ([
                    'Moeda' => 'Real brasileiro (BRL)',
                    'Forma de pagamento' => 'Cartão via Stripe Checkout',
                    'Repasses' => 'Automáticos, gerenciados pela Stripe',
                    'Chaves de API e segredos de webhook' => 'Configurados no ambiente do servidor',
                ] as $label => $value)
                    <label>
                        <span class="admin-label">{{ $label }}</span>
                        <select class="admin-input w-full" disabled>
                            <option>{{ $value }}</option>
                        </select>
                    </label>
                @endforeach
            </div>
        </div>
    </section>
@endsection
