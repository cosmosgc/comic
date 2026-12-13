<?php

namespace App\Http\Controllers;

use App\Services\StripeConnect;
use App\Services\StripeTipReconciler;
use App\Support\StripeWebhookSignature;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class StripeConnectWebhookController extends Controller
{
    private const CONNECTED_EVENTS = [
        'account.updated',
        'account.application.deauthorized',
        'capability.updated',
        'payment_intent.succeeded',
        'payment_intent.payment_failed',
        'charge.updated',
        'charge.refunded',
        'refund.created',
        'refund.updated',
        'refund.failed',
        'charge.dispute.created',
        'charge.dispute.updated',
        'charge.dispute.closed',
        'payout.paid',
        'payout.failed',
    ];

    private const PLATFORM_EVENTS = [
        'application_fee.created',
        'application_fee.refunded',
        'application_fee.refund.updated',
    ];

    public function connected(Request $request): Response
    {
        return $this->receive($request, $this->legacyStripe(), connected: true);
    }

    public function platform(Request $request): Response
    {
        return $this->receive($request, $this->legacyStripe(), connected: false);
    }

    public function liveConnected(Request $request): Response
    {
        return $this->receive($request, new StripeConnect(true), connected: true);
    }

    public function livePlatform(Request $request): Response
    {
        return $this->receive($request, new StripeConnect(true), connected: false);
    }

    private function legacyStripe(): StripeConnect
    {
        // Mantém destinos antigos compatíveis até a configuração dos destinos live dedicados.
        return new StripeConnect(filled(config('stripe_connect.live.secret')) ? false : null);
    }

    private function receive(Request $request, StripeConnect $stripe, bool $connected): Response
    {
        $secret = $stripe->webhookSecret($connected);

        if ($secret === '') {
            return response('Webhook não configurado.', 503);
        }

        if (! StripeWebhookSignature::matches($request, $secret)) {
            return response('Assinatura inválida.', 400);
        }

        $event = json_decode($request->getContent(), true);
        $eventId = $event['id'] ?? null;
        $type = $event['type'] ?? null;
        $livemode = $event['livemode'] ?? null;
        $created = $event['created'] ?? null;
        if (($event['object'] ?? null) !== 'event' || ! $this->matchesId($eventId, 'evt')
            || ! is_string($type) || ! is_bool($livemode) || ! is_int($created) || $created < 1) {
            return response('Evento inválido.', 400);
        }

        // Um destino de produção do Connect também pode receber eventos de teste.
        if ($livemode !== $stripe->livemode()
            || ! in_array($type, $connected ? self::CONNECTED_EVENTS : self::PLATFORM_EVENTS, true)) {
            return response()->noContent();
        }

        $account = $event['account'] ?? null;
        $object = $event['data']['object'] ?? null;
        $objectId = $object['id'] ?? null;
        if (($connected ? ! $this->matchesId($account, 'acct') : $account !== null)
            || ! is_string($objectId) || ! preg_match('/\A[a-zA-Z0-9_]{1,191}\z/', $objectId)) {
            return response('Evento fora do escopo ou sem objeto válido.', 400);
        }

        $accountId = $connected ? $account : ($object['account'] ?? null);

        (new StripeTipReconciler($stripe))->receive($type, $object, $account);

        DB::table('stripe_connect_events')->upsert([[
            'event_id' => $eventId,
            'type' => $type,
            'account_id' => $this->matchesId($accountId, 'acct') ? $accountId : null,
            'object_id' => $objectId,
            'livemode' => $livemode,
            'event_created' => $created,
            'received_at' => now(),
        ]], ['event_id'], ['event_id']);

        return response()->noContent();
    }

    private function matchesId(mixed $id, string $prefix): bool
    {
        return is_string($id) && preg_match('/\A'.$prefix.'_[a-zA-Z0-9]{1,100}\z/', $id) === 1;
    }
}
