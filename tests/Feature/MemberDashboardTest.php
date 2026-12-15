<?php

namespace Tests\Feature;

use App\Models\Comic;
use App\Models\User;
use Tests\TestCase;

class MemberDashboardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        $this->artisan('migrate');
        config([
            'premium.enabled' => false,
            'premium.stripe_secret' => null,
            'premium.stripe_webhook_secret' => null,
            'premium.gifts_enabled' => false,
            'premium.profile_themes' => true,
        ]);
    }

    public function test_guests_cannot_open_the_member_dashboard(): void
    {
        $this->get(route('member.dashboard'))->assertRedirect(route('login'));
    }

    public function test_member_sees_only_their_own_comics_and_totals(): void
    {
        $member = User::factory()->create(['admin_level' => 0]);
        $other = User::factory()->create();
        $other->following()->attach($member);
        $member->following()->attach(User::factory()->count(2)->create()->modelKeys());
        Comic::factory()->create(['user_id' => $member->id, 'title' => 'Minha publicação', 'view_count' => 17]);
        Comic::factory()->create([
            'user_id' => $member->id, 'title' => 'Meu lançamento', 'view_count' => 3,
            'published_at' => now()->addMonth(),
        ]);
        Comic::factory()->create(['user_id' => $other->id, 'title' => 'Publicação de outra conta', 'view_count' => 500]);

        $this->actingAs($member)->get(route('member.dashboard', ['user_id' => $other->id]))
            ->assertOk()
            ->assertSee('Minha publicação')
            ->assertSee('17 visualizações')
            ->assertSee('Meu lançamento')
            ->assertSee('Agendado para')
            ->assertDontSee('Publicação de outra conta')
            ->assertViewHas('totalViews', 20)
            ->assertViewHas('followersCount', 1)
            ->assertViewHas('followingCount', 2);
    }

    public function test_premium_actions_reflect_the_members_subscription_and_enabled_offers(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)->get(route('member.dashboard'))
            ->assertOk()
            ->assertSee('Você ainda não publicou nenhum comic')
            ->assertSee('Sem Premium ativo')
            ->assertSee(route('premium.index').'#resgatar')
            ->assertDontSee('Ver planos e assinar')
            ->assertDontSee('Presentear alguém com Premium')
            ->assertDontSee(route('premium.portal'))
            ->assertSee('Receber gorjetas')
            ->assertSee('Ainda indisponível');

        config([
            'services.stripe.enabled' => true,
            'premium.enabled' => true,
            'premium.stripe_secret' => 'sk_test_example',
            'premium.stripe_webhook_secret' => 'whsec_example',
            'premium.gifts_enabled' => true,
            'premium.currency' => 'BRL',
            'premium.amounts.monthly' => '9.90',
        ]);

        $this->get(route('member.dashboard'))
            ->assertOk()
            ->assertSee(route('premium.index').'#planos')
            ->assertSee(route('premium.index').'#presentear')
            ->assertDontSee(route('premium.portal'));

        $member->forceFill(['premium_status' => 'active', 'stripe_customer_id' => 'cus_member'])->save();

        $this->get(route('member.dashboard'))
            ->assertOk()
            ->assertSee('Assinatura ativa')
            ->assertSee(route('premium.portal'))
            ->assertSee(route('profile.edit').'#aparencia')
            ->assertDontSee('Ver planos e assinar');
    }

    public function test_gift_member_sees_the_expiration_instead_of_a_subscription_status(): void
    {
        $expiry = now()->addMonth();
        $member = User::factory()->create(['premium_gift_expires_at' => $expiry]);

        $this->actingAs($member)->get(route('member.dashboard'))
            ->assertOk()
            ->assertSee('Presente ativo até '.$expiry->format('d/m/Y'))
            ->assertDontSee('Assinatura ativa')
            ->assertDontSee(route('premium.portal'));
    }
}
