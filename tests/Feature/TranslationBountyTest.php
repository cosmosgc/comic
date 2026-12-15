<?php

namespace Tests\Feature;

use App\Models\BountySubmission;
use App\Models\Comic;
use App\Models\TranslationBounty;
use App\Models\User;
use App\Services\BountyPaymentGateway;
use App\Services\BountySourcePreview;
use App\Services\EhTagLookupService;
use App\Support\ImageStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

class TranslationBountyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        config(['bounties.enabled' => true]);
        $this->artisan('migrate');
        Storage::fake('local');
    }

    public function test_paused_bounties_block_new_activity_but_preserve_history_and_refunds(): void
    {
        $requester = User::factory()->create();
        $contributor = User::factory()->create(['experience' => 90]);
        $admin = User::factory()->create(['admin_level' => 1]);
        $this->actingAs($requester)->post(route('bounties.store'), $this->fields())->assertRedirect();
        $bounty = TranslationBounty::query()->sole();
        $this->actingAs($contributor)->post(route('bounties.contribute', $bounty), [
            'points' => 35, 'attempt' => (string) Str::uuid(),
        ])->assertRedirect();

        config(['bounties.enabled' => false]);
        $this->get(route('bounties.index'))->assertOk()
            ->assertSeeText('Os bounties estão temporariamente pausados.')->assertDontSeeText('Pedir tradução');
        $this->get(route('bounties.show', $bounty))->assertOk()
            ->assertDontSeeText('Enviar tradução')->assertDontSeeText('Reservar pontos');
        $this->get(route('bounties.mine'))->assertOk()->assertSeeText($bounty->title);
        $this->get(route('bounties.create'))->assertServiceUnavailable();
        $this->post(route('bounties.store'), $this->fields())->assertServiceUnavailable();
        $this->post(route('bounties.contribute', $bounty))->assertServiceUnavailable();
        $this->post(route('bounties.payments.contribute', $bounty))->assertServiceUnavailable();
        $this->post(route('cash.reserve', $bounty))->assertServiceUnavailable();
        $this->post(route('bounties.submissions.store', $bounty))->assertServiceUnavailable();
        $this->assertDatabaseCount('translation_bounties', 1);
        $this->assertSame(-35, $contributor->fresh()->bounty_point_adjustment);

        $this->actingAs($admin)->post(route('admin.bounties.cancel', $bounty), [
            'reason' => 'Encerrado durante a pausa.',
        ])->assertRedirect();
        $this->assertSame(0, $contributor->fresh()->bounty_point_adjustment);
    }

    public function test_points_are_reserved_once_and_released_to_the_only_approved_translator(): void
    {
        $requester = User::factory()->create();
        $contributor = User::factory()->create(['experience' => 90]);
        $translator = User::factory()->create(['admin_level' => 1, 'experience' => 40]);
        $other = User::factory()->create();
        $admin = User::factory()->create(['admin_level' => 1]);
        $this->get(route('bounties.index'))->assertOk();
        $this->actingAs($requester)->post(route('bounties.store'), $this->fields())->assertRedirect();
        $bounty = TranslationBounty::query()->sole();
        $contribute = route('bounties.contribute', $bounty);
        $attempt = ['points' => 35, 'attempt' => (string) Str::uuid()];
        $this->actingAs($contributor)->post($contribute, $attempt)->assertRedirect();
        $this->post($contribute, $attempt)->assertRedirect();
        $this->post($contribute, ['points' => 60, 'attempt' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertSame(-35, $contributor->fresh()->bounty_point_adjustment);
        $this->assertSame(90, $contributor->fresh()->experience);
        $this->assertSame(35, $bounty->fresh()->reward_points);
        $this->actingAs($requester)->patch(route('bounties.update', $bounty), [
            ...$this->fields(), 'title' => 'Título corrigido', 'source_url' => 'https://example.org/outro',
        ])->assertRedirect(route('bounties.show', $bounty));
        $this->assertSame('https://example.org/original', $bounty->fresh()->source_url);
        $this->assertSame('Título corrigido', $bounty->fresh()->title);

        $submission = $this->sendTranslation($translator, $bounty, 'Primeira tradução');
        $competing = $this->sendTranslation($other, $bounty, 'Segunda tradução');
        $this->assertDatabaseCount('comics', 0);
        $preview = route('bounties.submissions.page', [$submission, 1]);
        $this->actingAs($contributor)->get($preview)->assertNotFound();
        $this->actingAs($translator)->get($preview)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->get(route('bounties.submissions.show', $submission))->assertOk()->assertSee('Em revisão');
        $decision = ['decision' => 'approved', 'reason' => 'Tradução completa.'];
        $review = route('admin.bounties.decide', $submission);
        $this->post($review, $decision)->assertForbidden();
        $this->actingAs($admin)->get(route('admin.bounties.index'))->assertOk()->assertSee('Primeira tradução');
        $this->get($preview)->assertOk();
        try {
            $this->post($review, $decision)->assertRedirect();
            $this->post($review, $decision)->assertRedirect();
            $this->post(route('admin.bounties.decide', $competing), $decision)->assertConflict();
            $comic = Comic::query()->sole();
            $this->assertSame($translator->id, $comic->user_id);
            $this->assertSame('Autoria diferente', $comic->author);
            $this->assertSame(35, $translator->fresh()->bounty_point_adjustment);
            $this->assertDatabaseHas('bounty_contributions', ['attempt' => $attempt['attempt'], 'status' => 'delivered']);
            $this->assertDatabaseHas('translation_bounties', ['id' => $bounty->id, 'reward_status' => 'delivered', 'winner_id' => $translator->id]);
            $this->get(route('bounties.show', $bounty))->assertOk()->assertSee('Ler tradução aprovada');
            $this->get(route('comics.showBySlug', $comic->slug))->assertOk()->assertSee('Primeira tradução');
        } finally {
            foreach (Comic::query()->with('pages')->get() as $comic) {
                foreach ($comic->pages as $page) {
                    ImageStore::delete($page->image_path);
                }
            }
        }
    }

    public function test_expiry_returns_points_but_does_not_close_a_translation_waiting_for_review(): void
    {
        $requester = User::factory()->create();
        $payer = User::factory()->create(['experience' => 20]);
        $translator = User::factory()->create();
        $this->actingAs($requester)->post(route('bounties.store'), $this->fields())->assertRedirect();
        $this->post(route('bounties.store'), [...$this->fields(), 'title' => 'Pedido com tradução'])->assertRedirect();
        $open = TranslationBounty::query()->oldest('id')->firstOrFail();
        $waiting = TranslationBounty::query()->latest('id')->firstOrFail();
        foreach ([$open, $waiting] as $bounty) {
            $this->actingAs($payer)->post(route('bounties.contribute', $bounty), ['points' => 10, 'attempt' => (string) Str::uuid()])->assertRedirect();
        }
        $this->sendTranslation($translator, $waiting, 'Tradução pontual');
        $this->travel(3)->days();
        $this->artisan('bounties:expire')->assertSuccessful();
        $this->artisan('bounties:expire')->assertSuccessful();
        $this->assertSame('expired', $open->fresh()->status);
        $this->assertSame('open', $waiting->fresh()->status);
        $this->assertSame(-10, $payer->fresh()->bounty_point_adjustment);
    }

    public function test_ehentai_link_suggests_tags_without_importing_pages(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            config('taglookup.api_url') => Http::response(['gmetadata' => [['title' => 'Original', 'tags' => ['artist:fulano', 'language:japanese']]]]),
        ]);
        $this->actingAs(User::factory()->create())->postJson(route('bounties.preview'), [
            'source' => 'ehentai', 'source_url' => 'https://e-hentai.org/g/12345/abcdef0123/',
        ])->assertOk()->assertJson(['title' => 'Original', 'tags' => ['fulano', 'japanese']]);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('comics', 0);
    }

    public function test_new_bounties_cannot_use_the_previous_direct_payment_model(): void
    {
        $this->actingAs(User::factory()->create())->get(route('bounties.create'))->assertOk()->assertDontSee('Reais (BRL)');
        $this->post(route('bounties.store'), [...$this->fields(), 'reward_type' => 'brl'])->assertInvalid(['reward_type']);
        $this->assertDatabaseCount('translation_bounties', 0);
    }

    public function test_cash_contributions_can_repeat_and_are_refundable_after_deadline_even_with_a_submission(): void
    {
        $gateway = $this->cashGateway();
        $owner = User::factory()->create();
        $bounty = $this->legacyCashBounty($owner);
        $this->actingAs($owner);
        $this->get(route('bounties.show', $bounty))->assertSeeText('Adicionar recompensa');
        $first = $this->fundCash($bounty, 1500);
        $second = $this->fundCash($bounty, 2200);
        $pending = $this->startCash($bounty, 800);
        $submission = $this->sendTranslation(User::factory()->create(), $bounty, 'Ainda em revisão');
        $this->assertSame(3700, $bounty->fresh()->reward_cents);

        $refund = route('bounties.payments.refund', $first);
        $this->actingAs($owner)->post($refund)->assertConflict();
        $this->travel(3)->days();
        $this->actingAs(User::factory()->create(['admin_level' => 1]))->post(route('admin.bounties.decide', $submission), [
            'decision' => 'approved', 'reason' => 'Prazo já encerrado.',
        ])->assertConflict();
        $this->post($refund)->assertNotFound();
        $this->confirmCash($pending, 800);
        $this->assertSame(3700, $bounty->fresh()->reward_cents);
        $this->assertDatabaseHas('bounty_payments', ['id' => $pending, 'status' => 'refundable']);
        $this->artisan('bounties:expire')->assertSuccessful();
        $this->actingAs($owner)->get(route('bounties.mine'))->assertOk()->assertSee('Solicitar devolução');

        $gateway->shouldReceive('refund')->once()->with('bounty-refund-'.$first, 'pay-'.$first, 1500)->andReturnTrue();
        $this->post($refund)->assertRedirect();
        $this->post($refund)->assertRedirect();
        $this->assertDatabaseHas('bounty_payments', ['id' => $first, 'status' => 'refunded']);
        $this->assertDatabaseHas('bounty_payments', ['id' => $second, 'status' => 'confirmed']);
        $this->assertSame('expired', $bounty->fresh()->status);
        $this->assertDatabaseCount('comics', 0);
    }

    public function test_cash_approval_retries_the_same_payout_to_the_verified_translator(): void
    {
        $gateway = $this->cashGateway();
        $owner = User::factory()->create();
        $bounty = $this->legacyCashBounty($owner);
        $this->actingAs($owner);
        $attempt = $this->fundCash($bounty, 1500);
        $translator = User::factory()->create();
        $submission = $this->sendTranslation($translator, $bounty, 'Obra aprovada em reais');
        $gateway->shouldReceive('recipient')->once()->withArgs(fn (User $winner): bool => $winner->is($translator))->andReturn('recebedor-verificado');
        $gateway->shouldReceive('payout')->twice()->with('bounty-payout-'.$bounty->id, 'recebedor-verificado', 1500, ['pay-'.$attempt])
            ->andReturn(false, true);
        try {
            $this->actingAs(User::factory()->create(['admin_level' => 1]))->post(route('admin.bounties.decide', $submission), [
                'decision' => 'approved', 'reason' => 'Tradução aprovada.',
            ])->assertRedirect();
            $this->assertSame('payout_pending', $bounty->fresh()->reward_status);
            $this->assertSame($translator->id, $bounty->fresh()->winner_id);
            $this->actingAs($owner)->post(route('bounties.payments.refund', $attempt))->assertConflict();
            $this->actingAs(User::factory()->create(['admin_level' => 1]))->post(route('admin.bounties.payout', $bounty))->assertRedirect();
            $this->post(route('admin.bounties.payout', $bounty))->assertRedirect();
            $this->assertSame('delivered', $bounty->fresh()->reward_status);
        } finally {
            foreach (Comic::query()->with('pages')->get() as $comic) {
                foreach ($comic->pages as $page) {
                    ImageStore::delete($page->image_path);
                }
            }
        }
    }

    private function cashGateway(): MockInterface
    {
        $gateway = \Mockery::mock(BountyPaymentGateway::class);
        $gateway->shouldReceive('identifier')->andReturn('example:sandbox');
        $gateway->shouldReceive('livemode')->andReturnFalse();
        $gateway->shouldReceive('checkout')->andReturn('https://pay.example.org/checkout');
        $gateway->shouldReceive('confirmedPayment')->andReturnUsing(function ($request) {
            abort_unless($request->header('X-Test-Signature') === 'valid', 403);

            return $request->all();
        });
        $this->app->instance(BountyPaymentGateway::class, $gateway);

        return $gateway;
    }

    private function startCash(TranslationBounty $bounty, int $cents): string
    {
        $attempt = (string) Str::uuid();
        $this->post(route('bounties.payments.contribute', $bounty), [
            'attempt' => $attempt, 'amount' => number_format($cents / 100, 2, ',', ''),
        ])->assertRedirect('https://pay.example.org/checkout');

        return $attempt;
    }

    private function confirmCash(string $attempt, int $cents): void
    {
        $data = ['attempt' => $attempt, 'payment_id' => 'pay-'.$attempt, 'cents' => $cents, 'currency' => 'BRL'];
        $this->postJson(route('bounties.payments.webhook'), $data, ['X-Test-Signature' => 'invalid'])->assertForbidden();
        $this->postJson(route('bounties.payments.webhook'), $data, ['X-Test-Signature' => 'valid'])->assertNoContent();
        $this->postJson(route('bounties.payments.webhook'), $data, ['X-Test-Signature' => 'valid'])->assertNoContent();
    }

    private function fundCash(TranslationBounty $bounty, int $cents): string
    {
        $attempt = $this->startCash($bounty, $cents);
        $this->confirmCash($attempt, $cents);

        return $attempt;
    }

    private function legacyCashBounty(User $owner): TranslationBounty
    {
        return TranslationBounty::query()->create([
            ...$this->fields(), 'user_id' => $owner->id, 'reward_type' => 'brl', 'payment_gateway' => 'example:sandbox',
        ])->refresh();
    }

    public function test_requested_changes_keep_files_private_and_cancellation_returns_the_reservation_once(): void
    {
        $owner = User::factory()->create();
        $payer = User::factory()->create(['experience' => 20]);
        $translator = User::factory()->create();
        $admin = User::factory()->create(['admin_level' => 1]);
        $this->actingAs($owner)->post(route('bounties.store'), $this->fields())->assertRedirect();
        $bounty = TranslationBounty::query()->sole();
        $this->actingAs($payer)->post(route('bounties.contribute', $bounty), ['points' => 10, 'attempt' => (string) Str::uuid()])->assertRedirect();
        $first = $this->sendTranslation($translator, $bounty, 'Versão inicial');
        $this->actingAs($admin)->post(route('admin.bounties.decide', $first), [
            'decision' => 'changes', 'reason' => 'Confira a ordem.',
        ])->assertRedirect();
        $this->actingAs($translator)->get(route('bounties.submissions.show', $first))
            ->assertOk()->assertSee('Confira a ordem.')->assertSee('Enviar nova versão');
        $second = $this->sendTranslation($translator, $bounty, 'Versão revisada');
        $cancel = route('admin.bounties.cancel', $bounty);
        $this->actingAs($admin)->post($cancel, ['reason' => 'Pedido duplicado.'])->assertRedirect();
        $this->post($cancel, ['reason' => 'Pedido duplicado.'])->assertRedirect();
        $this->assertSame(0, $payer->fresh()->bounty_point_adjustment);
        $this->assertDatabaseCount('comics', 0);
        $this->assertSame('closed', $second->fresh()->status);
        $this->assertDatabaseHas('bounty_decisions', ['decision' => 'cancelled', 'reason' => 'Pedido duplicado.']);
        $this->assertDatabaseHas('translation_bounties', ['id' => $bounty->id, 'reward_status' => 'returned']);
    }

    public function test_external_thumbnail_requires_confirmation_and_can_be_replaced_or_removed_after_funding(): void
    {
        $thumbnail = UploadedFile::fake()->image('miniatura.png');
        $png = file_get_contents($thumbnail->getRealPath());
        $source = new class(app(EhTagLookupService::class), $png) extends BountySourcePreview
        {
            public function __construct(EhTagLookupService $eh, private string $png)
            {
                parent::__construct($eh);
            }

            protected function download(string $url, int $limit, int $redirects = 0): ?array
            {
                return match ($url) {
                    'https://example.org/original' => [
                        'type' => 'text/html', 'url' => $url,
                        'body' => '<meta property="og:title" content="Título sugerido"><meta property="og:image" content="/capa.png">',
                    ],
                    'https://example.org/capa.png' => ['type' => 'image/png', 'url' => $url, 'body' => $this->png],
                    default => null,
                };
            }
        };
        $this->app->instance(BountySourcePreview::class, $source);
        $owner = User::factory()->create();
        $this->actingAs($owner)->get(route('bounties.create'))->assertOk()->assertSee('Buscar prévia');
        $data = $this->fields();
        $preview = $this->postJson(route('bounties.preview'), $data)->assertOk()->assertJsonPath('title', 'Título sugerido');
        $token = $preview->json('token');
        $this->assertStringStartsWith('data:image/png;base64,', $preview->json('image'));
        $this->post(route('bounties.store'), [...$data, 'thumbnail_token' => $token])->assertRedirect();
        $bounty = TranslationBounty::query()->sole();
        $this->assertNull($bounty->thumbnail);

        $edit = route('bounties.update', $bounty);
        try {
            $this->patch($edit, [...$data, 'thumbnail_action' => 'preview', 'thumbnail_token' => $token])->assertRedirect();
            $suggested = $bounty->fresh()->thumbnail;
            $this->assertFileExists(public_path($suggested));
            $payer = User::factory()->create(['experience' => 1]);
            $this->actingAs($payer)->post(route('bounties.contribute', $bounty), [
                'points' => 1, 'attempt' => (string) Str::uuid(),
            ])->assertRedirect();
            $this->actingAs($owner)->patch($edit, [...$data, 'thumbnail' => UploadedFile::fake()->image('nova.png')])->assertRedirect();
            $replacement = $bounty->fresh()->thumbnail;
            $this->assertNotSame($suggested, $replacement);
            $this->assertFileDoesNotExist(public_path($suggested));
            $this->assertFileExists(public_path($replacement));
            $this->patch($edit, [...$data, 'thumbnail_action' => 'remove'])->assertRedirect();
            $this->assertNull($bounty->fresh()->thumbnail);
            $this->assertFileDoesNotExist(public_path($replacement));
            $this->assertSame(1, $bounty->fresh()->reward_points);
        } finally {
            ImageStore::delete($bounty->fresh()->thumbnail);
        }
    }

    private function fields(): array
    {
        return [
            'title' => 'Comic original', 'source' => 'other', 'source_url' => 'https://example.org/original',
            'scope' => 'Traduzir todas as páginas.', 'source_language' => 'JA', 'target_language' => 'PT-BR',
            'deadline' => now()->addDays(2)->format('Y-m-d H:i:s'),
        ];
    }

    private function sendTranslation(User $translator, TranslationBounty $bounty, string $title): BountySubmission
    {
        $this->actingAs($translator)->get(route('bounties.upload', $bounty))->assertOk()->assertSee('Enviar tradução');
        $response = $this->withHeader('Accept', 'application/json')->post(route('bounties.submissions.store', $bounty), [
            'title' => $title, 'author' => 'Autoria diferente', 'expected_pages' => 2,
            'images' => [UploadedFile::fake()->image('primeira.png')],
        ])->assertOk();
        $submission = BountySubmission::query()->findOrFail($response->json('comic_id'));
        $this->postJson(route('bounties.submissions.finish', $submission))->assertConflict();
        $this->post(route('bounties.submissions.append', $submission), [
            'position' => 2, 'image' => UploadedFile::fake()->image('segunda.png'),
        ])->assertOk();
        $this->postJson(route('bounties.submissions.finish', $submission))->assertOk();

        return $submission;
    }
}
