<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;

interface CashWalletGateway
{
    /** Identifica de forma permanente o provedor, a conta e o ambiente, sem incluir credenciais. */
    public function identifier(): string;

    public function livemode(): bool;

    /** Retorna a URL HTTPS do checkout. Repetir a operação deve reutilizar a sessão. */
    public function checkout(string $operation, int $grossCents, string $returnUrl): string;

    /**
     * Valida assinatura, conta e status canônico da cobrança. Em estorno ou contestação perdida,
     * informe o total cumulativo definitivo revertido, sem somar novamente eventos sobrepostos.
     * Não informe contestações em andamento como reversões.
     *
     * @return array{operation: string, reference: string, currency: string, amount_cents: int, reversed_cents?: int}|null
     */
    public function confirmedTopUp(Request $request): ?array;

    public function verifiedRecipient(User $user): ?string;

    /** Retorna pending, paid ou failed (falha definitiva). A operação é idempotente entre tentativas. */
    public function withdraw(string $operation, string $recipient, int $netCents): string;
}
