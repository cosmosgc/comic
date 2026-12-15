<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;

interface BountyPaymentGateway
{
    /** Identificador estável que inclui a conta do provedor e o ambiente. */
    public function identifier(): string;

    public function livemode(): bool;

    /** Retorna apenas uma URL HTTPS do provedor. O mesmo aporte deve reutilizar a sessão. */
    public function checkout(string $attempt, int $cents, string $returnUrl): string;

    /**
     * Validar a assinatura e aceitar somente pagamentos com fundos disponíveis para repasse ou devolução.
     *
     * @return array{attempt: string, payment_id: string, cents: int, currency: string}|null
     */
    public function confirmedPayment(Request $request): ?array;

    /** Retorna o identificador já verificado de uma conta ou null, sem chamadas externas. */
    public function recipient(User $user): ?string;

    /** A mesma operação deve ser idempotente, inclusive após falhas de conexão. */
    public function refund(string $operation, string $paymentId, int $cents): bool;

    /** Confirma a entrega integral dos fundos identificados, com idempotência pela operação. */
    public function payout(string $operation, string $recipient, int $cents, array $paymentIds): bool;
}
