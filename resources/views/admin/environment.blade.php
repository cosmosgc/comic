@extends('layouts.admin-layout')
@section('title', 'Editor .env')
@section('page-title', 'Editor .env')
@section('content')
    <div class="space-y-4">
        <div class="admin-card">
            <div class="admin-card-body space-y-2">
                <p>Compare as configurações do ambiente local com o {{ $comparison['host'] ?? 'host remoto' }}. Cada ação grava somente a variável da linha selecionada.</p>
                <p class="text-sm opacity-75">Chaves, senhas, configurações de banco, depuração e credenciais de deploy não são exibidas nem editadas por esta tela.</p>
                <p class="text-sm opacity-75">Se o host estiver usando cache de configuração, limpe o cache no painel remoto após salvar. Configurações salvas no painel Premium podem sobrepor os valores do arquivo.</p>
            </div>
        </div>

        @if (session('success'))
            <p class="admin-alert admin-alert-success" role="status">{{ session('success') }}</p>
        @endif
        @if ($errors->any() || $error)
            <p class="admin-alert admin-alert-danger" role="alert">{{ $errors->first() ?: $error }}</p>
        @endif

        @if ($comparison)
            <div class="admin-card">
                <div class="admin-card-body divide-y divide-zinc-200 dark:divide-zinc-800">
                    @foreach ($comparison['rows'] as $key => $row)
                        <section class="grid gap-3 py-4 first:pt-0 last:pb-0 lg:grid-cols-2" aria-labelledby="field-{{ $key }}">
                            <div class="space-y-1">
                                <h2 id="field-{{ $key }}" class="font-semibold">{{ $row['label'] }}</h2>
                                <code class="text-sm">{{ $key }}</code>
                                <dl class="grid gap-2 text-sm sm:grid-cols-2">
                                    <div><dt class="font-medium">Local</dt><dd class="wrap-break-word">{{ $row['local'] ?? '—' }}</dd></div>
                                    <div><dt class="font-medium">Remoto</dt><dd class="wrap-break-word">{{ $row['remote'] ?? '—' }}</dd></div>
                                </dl>
                            </div>
                            <form method="POST" action="{{ route('admin.environment.update') }}" class="space-y-2">
                                @csrf
                                <input type="hidden" name="key" value="{{ $key }}">
                                <input type="hidden" name="revision" value="{{ $comparison['revision'] }}">
                                <label for="value-{{ $key }}" class="admin-label">Novo valor remoto</label>
                                <input id="value-{{ $key }}" name="value" type="text" maxlength="120" value="{{ $row['remote'] }}" class="admin-input block w-full">
                                <div class="flex flex-wrap gap-2">
                                    <button name="source" value="manual" class="admin-btn admin-btn-primary">Salvar no remoto</button>
                                    <button name="source" value="local" class="admin-btn admin-btn-secondary" @disabled($row['local'] === null || $row['local'] === $row['remote'])>Copiar local para o remoto</button>
                                </div>
                            </form>
                        </section>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
@endsection
