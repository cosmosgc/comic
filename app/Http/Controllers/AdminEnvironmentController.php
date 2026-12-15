<?php

namespace App\Http\Controllers;

use App\Services\Deploy\DeployConnectionException;
use App\Services\Deploy\DeployException;
use App\Services\Deploy\RemoteEnvironmentEditor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class AdminEnvironmentController extends Controller
{
    public function show(RemoteEnvironmentEditor $editor): Response
    {
        abort_unless(app()->isLocal(), 404);
        $comparison = null;
        $error = null;
        try {
            $comparison = $editor->compare();
        } catch (DeployConnectionException) {
            $error = 'Não foi possível ler o .env remoto por FTPS.';
        } catch (DeployException $exception) {
            $error = $exception->getMessage();
        }

        return response()->view('admin.environment', compact('comparison', 'error'), headers: ['Cache-Control' => 'private, no-store']);
    }

    public function update(Request $request, RemoteEnvironmentEditor $editor): RedirectResponse
    {
        abort_unless(app()->isLocal(), 404);
        $data = $request->validate([
            'key' => ['required', Rule::in(array_keys(RemoteEnvironmentEditor::FIELDS))],
            'source' => ['required', Rule::in(['local', 'manual'])],
            'value' => ['nullable', 'string', 'max:120'],
            'revision' => ['required', 'size:64', 'regex:/\A[a-f0-9]+\z/'],
        ]);
        try {
            $changed = $editor->update($data['key'], $data['source'], $data['value'] ?? null, $data['revision']);
        } catch (DeployConnectionException) {
            return redirect()->route('admin.environment.show')->withErrors(['environment' => 'Falha na comunicação FTPS. Confira o valor remoto antes de tentar novamente.']);
        } catch (DeployException $exception) {
            return redirect()->route('admin.environment.show')->withErrors(['environment' => $exception->getMessage()]);
        }
        if ($changed) {
            Log::notice('Variável do ambiente remoto atualizada pelo editor.', [
                'variable' => $data['key'], 'admin_id' => $request->user()->id,
            ]);
        }

        return redirect()->route('admin.environment.show')->with('success', $changed
            ? 'Variável atualizada e conferida no .env remoto.'
            : 'A variável já tem esse valor no .env remoto.');
    }
}
