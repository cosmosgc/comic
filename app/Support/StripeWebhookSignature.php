<?php

namespace App\Support;

use Illuminate\Http\Request;

class StripeWebhookSignature
{
    public static function matches(Request $request, string $secret): bool
    {
        $parts = [];
        foreach (explode(',', (string) $request->header('Stripe-Signature')) as $part) {
            if (str_contains($part, '=')) {
                [$key, $value] = explode('=', trim($part), 2);
                $parts[$key][] = $value;
            }
        }

        $timestamp = filter_var($parts['t'][0] ?? null, FILTER_VALIDATE_INT);
        if ($secret === '' || ! $timestamp || abs(time() - $timestamp) > 300) {
            return false;
        }

        $signature = hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret);

        return collect($parts['v1'] ?? [])->contains(fn (string $value): bool => hash_equals($signature, $value));
    }
}
