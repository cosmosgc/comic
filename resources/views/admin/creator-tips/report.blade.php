@extends('layouts.admin-layout')

@section('title', 'Relatório geral de gorjetas')
@section('page-title', 'Relatório geral de gorjetas')

@section('content')
    <div class="admin-card">
        <div class="admin-card-body space-y-4">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <form method="GET" action="{{ route('admin.creator-tips.report') }}" class="flex flex-wrap items-end gap-3">
                    <label>
                        <span class="admin-label">Ambiente</span>
                        <select name="environment" class="admin-input">
                            <option value="live" @selected($environment === 'live')>Produção</option>
                            <option value="sandbox" @selected($environment === 'sandbox')>Sandbox</option>
                        </select>
                    </label>
                    <label>
                        <span class="admin-label">Mês do pagamento (UTC)</span>
                        <input type="month" name="month" value="{{ $month }}" class="admin-input" required>
                    </label>
                    <button type="submit" class="admin-btn admin-btn-primary">Consultar</button>
                </form>
                <div class="flex flex-wrap gap-2">
                    <a href="{{ route('admin.creator-tips.export', compact('environment', 'month')) }}" class="admin-btn admin-btn-secondary">Baixar relatório CSV</a>
                    <a href="{{ route('admin.creator-tips.index') }}" class="admin-btn admin-btn-secondary">Configurações de gorjetas</a>
                </div>
            </div>
            @if ($errors->any())
                <p class="admin-alert admin-alert-danger">{{ $errors->first() }}</p>
            @endif
            @include('tips.report-summary')
            @include('tips.report-table', ['showCreator' => true])
        </div>
    </div>
@endsection
