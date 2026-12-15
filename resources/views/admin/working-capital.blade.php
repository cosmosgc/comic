@php($formatCapital = fn (int $cents) => 'R$ '.\App\Services\CashWallet::format($cents))
<section class="admin-card" id="capital-de-giro" aria-labelledby="working-capital-title">
    <div class="admin-card-body space-y-4">
        <div>
            <h2 id="working-capital-title" class="text-lg font-bold">Capital de giro</h2>
            <p class="mt-1 text-sm opacity-75">Estimativa em reais para cobrir despesas, reservas e compromissos da carteira. Este saldo é informado manualmente e não depende do mês selecionado no relatório.</p>
        </div>
        <dl class="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <div class="rounded-lg border border-zinc-300 p-3 dark:border-zinc-700">
                <dt class="text-sm">Caixa disponível</dt>
                <dd class="font-semibold tabular-nums">{{ $workingCapital['available'] === null ? 'Não informado' : $formatCapital($workingCapital['available']) }}</dd>
            </div>
            <div class="rounded-lg border border-zinc-300 p-3 dark:border-zinc-700">
                <dt class="text-sm">{{ $workingCapital['wallet'] === null ? 'Subtotal da meta (sem carteira)' : 'Meta de caixa sugerida' }}</dt>
                <dd class="font-semibold tabular-nums">{{ $formatCapital($workingCapital['target']) }}</dd>
            </div>
            <div class="rounded-lg border border-zinc-300 p-3 dark:border-zinc-700">
                <dt class="text-sm">Diferença em relação à meta</dt>
                @if ($workingCapital['difference'] === null)
                    <dd>Informe o saldo para calcular.</dd>
                @elseif ($workingCapital['difference'] < 0)
                    <dd class="font-semibold tabular-nums">Faltam {{ $formatCapital(abs($workingCapital['difference'])) }}</dd>
                @elseif ($workingCapital['difference'] === 0)
                    <dd>Caixa no valor da {{ $workingCapital['wallet'] === null ? 'meta parcial' : 'meta' }}</dd>
                @else
                    <dd class="font-semibold tabular-nums">{{ $formatCapital($workingCapital['difference']) }} acima da {{ $workingCapital['wallet'] === null ? 'meta parcial' : 'meta' }}</dd>
                @endif
            </div>
        </dl>

        @if ($workingCapital['wallet'] === null)
            <p class="text-sm opacity-75">Sem provedor ativo em produção ou sem cotação da carteira. O subtotal considera apenas despesas e reserva extra; ele não confirma a cobertura dos saldos dos usuários.</p>
        @else
            <p class="text-sm">Compromissos brutos da carteira nas contas ativas em produção: <strong>{{ $formatCapital($workingCapital['wallet']['total']) }}</strong>.
                Desse total, <strong>{{ $formatCapital($workingCapital['wallet']['withdrawing']) }}</strong> já está reservado para saques.</p>
        @endif
        <p class="text-sm opacity-75">Meta = compromissos brutos da carteira + despesas informadas + reserva extra. Não conte saldo pendente de liquidação nem some duas vezes valores em transferência entre o provedor e o banco.</p>

        @if (session('workingCapitalSaved'))
            <p class="admin-alert admin-alert-success" role="status">{{ session('workingCapitalSaved') }}</p>
        @endif
        <form method="POST" action="{{ route('admin.monetization.working-capital') }}" class="grid gap-3 sm:grid-cols-2">
            @csrf
            @foreach (\App\Services\WorkingCapital::FIELDS as $field => $label)
                <label>
                    <span class="admin-label">{{ $label }} (R$)</span>
                    <input class="admin-input block w-full" name="{{ $field }}" inputmode="decimal" maxlength="12" required
                           value="{{ old($field, $workingCapital['inputs'][$field] === null ? '' : number_format($workingCapital['inputs'][$field] / 100, 2, ',', '')) }}">
                    @error($field)<span class="block text-sm">{{ $message }}</span>@enderror
                </label>
            @endforeach
            <div class="flex flex-wrap items-center gap-3 sm:col-span-2">
                <button class="admin-btn admin-btn-primary">Salvar valores</button>
                @if ($workingCapital['updated_at'])
                    <span class="text-sm opacity-75">Última atualização: {{ $workingCapital['updated_at']->timezone(config('app.display_timezone'))->format('d/m/Y H:i') }}</span>
                @endif
            </div>
        </form>
    </div>
</section>
