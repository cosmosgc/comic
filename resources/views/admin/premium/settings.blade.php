@extends('layouts.admin-layout')

@section('title', 'Configurações do Premium')
@section('page-title', 'Configurações do Premium')

@section('content')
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

    <div class="admin-card mb-5 max-w-3xl">
        <div class="admin-card-body space-y-2 text-sm">
            <p>Ative apenas benefícios opcionais: leitura, publicações, avatar e banner do perfil continuam gratuitos.</p>
            <p>Para oferecer Premium pré-pago, presentes e apoios avulsos via Pix, configure <code>PUSHINPAY_ENABLED</code>, <code>PUSHINPAY_TOKEN</code> e <code>PUSHINPAY_WEBHOOK_SECRET</code> no servidor. Ative as opções desejadas e informe os valores em BRL.</p>
            @unless (config('services.stripe.enabled'))
                <p>Novos pagamentos pela Stripe estão desativados. Para habilitá-los, defina <code>STRIPE_ENABLED=true</code> no ambiente do servidor.</p>
            @endunless
            <p>Chave da API Stripe: <strong>{{ $stripeKeyConfigured ? 'configurada' : 'pendente' }}</strong> · Assinatura de webhook: <strong>{{ $webhookConfigured ? 'configurada' : 'pendente' }}</strong></p>
            <p class="text-xs opacity-60">Por segurança, configure <code>STRIPE_SECRET</code> e <code>STRIPE_WEBHOOK_SECRET</code> no ambiente do servidor, não neste formulário. Registre o webhook em <code>{{ route('stripe.webhook') }}</code> para <code>customer.subscription.created/updated/deleted</code>, <code>invoice.paid</code>, <code>checkout.session.completed</code>, <code>checkout.session.async_payment_succeeded</code>, <code>charge.refunded</code> e <code>charge.dispute.created</code>. A assinatura exige ambas as chaves e um valor; o apoio avulso exige a chave da API e ao menos um valor. Para incluir apoios no painel e emitir presentes, o webhook assinado também é obrigatório.</p>
        </div>
    </div>
    <div class="admin-card mb-5 max-w-3xl">
        <div class="admin-card-body space-y-2 text-sm">
            <h2 class="text-lg font-semibold">Transparência do apoio</h2>
            <p>Contribuições avulsas, Premium pré-pago, faturas de assinatura e presentes confirmados, excluídos integralmente os pagamentos com estorno ou contestação. Só aparecem faturas com vínculo verificável a uma assinatura Premium.</p>
            <p class="text-xs opacity-60">
                @if ($reconciliationCursor === 'done')
                    Histórico de faturas disponíveis verificado. Reinicie a verificação quando quiser atualizar o registro.
                @else
                    Histórico anterior ainda não totalmente verificado; os totais podem estar incompletos.
                @endif
            </p>
            @if ($stripeKeyConfigured)
                <form method="POST" action="{{ route('admin.premium.reconcile') }}" class="flex flex-wrap gap-2">
                    @csrf
                    @if ($reconciliationCursor === 'done')
                        <input type="hidden" name="restart" value="1">
                    @endif
                    <button class="admin-btn admin-btn-secondary">
                        {{ $reconciliationCursor === 'done' ? 'Rever histórico na Stripe' : 'Verificar próximas faturas antigas' }}
                    </button>
                </form>
            @endif
            @forelse ($totals as $currency => $cents)
                <p>{{ strtoupper($currency) }} {{ number_format($cents / 100, 2, ',', '.') }} recebidos</p>
            @empty
                <p>Nenhum pagamento confirmado registrado.</p>
            @endforelse
            <p>Neste mês ({{ config('premium.currency') }}): {{ number_format($monthTotal / 100, 2, ',', '.') }}.
                @if ($operatingCostCents > 0)
                    Referência mensal informada: {{ number_format($operatingCostCents / 100, 2, ',', '.') }}
                    ({{ min(100, round($monthTotal / $operatingCostCents * 100)) }}% coberto por esses pagamentos).
                @else
                    Informe o custo mensal abaixo para ver a comparação.
                @endif
            </p>
            <p class="text-xs opacity-60">Valores agregados: nenhuma identidade de pagador ou ranking é exibido. Faturas pagas com crédito sem novo pagamento não entram no total. Confirme receitas, estornos parciais, taxas e custos com a contabilidade da Stripe; estes números não substituem relatórios financeiros.</p>
        </div>
    </div>

    <form method="POST" action="{{ route('admin.premium.update') }}" class="admin-card max-w-3xl">
        @csrf
        <div class="admin-card-body space-y-5">
            @foreach ($definitions as $key => $definition)
                @php($value = old($key, $values[$key] ?? null))
                @if ($definition['type'] === 'bool')
                    <div>
                        <input type="hidden" name="{{ $key }}" value="0">
                        <label class="admin-check">
                            <input type="checkbox" name="{{ $key }}" value="1" @checked((bool) $value)>
                            {{ $definition['label'] }}
                        </label>
                        <p class="mt-1 text-xs opacity-60">{{ $definition['hint'] }}</p>
                    </div>
                @elseif ($definition['type'] === 'currency')
                    <div>
                        <label class="admin-label" for="currency">{{ $definition['label'] }}</label>
                        <select id="currency" name="currency" class="admin-input w-full">
                            <option value="BRL" @selected($value === 'BRL')>Real brasileiro (R$)</option>
                            <option value="USD" @selected($value === 'USD')>Dólar americano (US$)</option>
                            <option value="EUR" @selected($value === 'EUR')>Euro (€)</option>
                        </select>
                        <p class="mt-1 text-xs opacity-60">{{ $definition['hint'] }}</p>
                    </div>
                @else
                    <div>
                        <label class="admin-label" for="{{ $key }}">{{ $definition['label'] }}</label>
                        <input id="{{ $key }}" name="{{ $key }}" value="{{ $value }}" placeholder="9,90"
                               type="text" inputmode="decimal" class="admin-input w-full" autocomplete="off">
                        <p class="mt-1 text-xs opacity-60">{{ $definition['hint'] }}</p>
                        @error($key)<p class="mt-1 text-xs text-rose-400">{{ $message }}</p>@enderror
                    </div>
                @endif
            @endforeach
        </div>
        <div class="admin-card-body border-t border-zinc-200 dark:border-zinc-800">
            <button type="submit" class="admin-btn admin-btn-primary">Salvar configurações</button>
        </div>
    </form>

    <p class="mt-4 max-w-3xl text-xs opacity-60">
        Os valores são cobrados na moeda escolhida. Alterar preços afeta apenas novos pagamentos; assinaturas atuais mantêm o valor aceito na Stripe. Desligar qualquer oferta não cancela cobranças existentes. O apoio avulso é independente da assinatura.
    </p>
@endsection
