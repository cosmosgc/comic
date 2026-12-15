<?php

namespace App\Services;

interface CashTopUpLookup
{
    /** @return array{operation: string, reference: string, currency: string, amount_cents: int, reversed_cents?: int}|null */
    public function settledTopUp(string $operation): ?array;
}
