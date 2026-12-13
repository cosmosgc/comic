<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

/**
 * Admin user list (issues.md #10): the table shows a role badge derived
 * from admin_level — it used to print a `role` attribute that does not
 * exist — and the list only selects the columns it renders.
 */
class AdminUsersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Isolated scratch database: never touches the dev MySQL.
        config(['database.default' => 'sqlite']);
        config(['database.connections.sqlite.database' => ':memory:']);
        $this->artisan('migrate');
    }

    public function test_user_list_shows_a_role_badge_for_each_account(): void
    {
        $admin = User::factory()->create(['admin_level' => 1, 'name' => 'Adminzinho']);
        User::factory()->create(['admin_level' => 0, 'name' => 'Membrozinho']);

        $this->actingAs($admin)
            ->get('/admin/users')
            ->assertOk()
            ->assertSee('Adminzinho')
            ->assertSee('Membrozinho')
            ->assertSee('admin-badge-success">Admin', false)
            ->assertSee('>Usuário</span>', false);
    }

    public function test_non_admin_cannot_open_the_user_list(): void
    {
        $member = User::factory()->create(['admin_level' => 0]);

        $this->actingAs($member)->get('/admin/users')->assertRedirect('/');
    }

    public function test_admin_can_select_and_change_another_users_role(): void
    {
        $admin = User::factory()->create(['admin_level' => 1]);
        $member = User::factory()->create(['admin_level' => 0]);

        $this->actingAs($admin)
            ->get(route('admin.users.edit', $member->id))
            ->assertOk()
            ->assertSee('name="admin_level"', false)
            ->assertSee('value="0" selected', false);

        $this->put(route('admin.users.update', $member->id), [
            'name' => $member->name,
            'email' => $member->email,
            'admin_level' => '1',
        ])->assertRedirect(route('admin.users.index'));

        $this->assertSame(1, (int) $member->fresh()->admin_level);
        $this->get(route('admin.users.edit', $member->id))
            ->assertSee('value="1" selected', false);

        $this->put(route('admin.users.update', $member->id), [
            'name' => $member->name,
            'email' => $member->email,
            'admin_level' => '0',
        ])->assertRedirect(route('admin.users.index'));

        $this->assertSame(0, (int) $member->fresh()->admin_level);
    }

    public function test_role_update_rejects_invalid_values_and_self_demotion(): void
    {
        $admin = User::factory()->create(['admin_level' => 1]);
        $member = User::factory()->create(['admin_level' => 0]);
        $this->actingAs($admin);

        $this->put(route('admin.users.update', $member->id), [
            'name' => 'Nome alterado',
            'email' => $member->email,
            'admin_level' => '2',
        ])->assertSessionHasErrors('admin_level');
        $this->assertSame(0, (int) $member->fresh()->admin_level);
        $this->assertSame($member->name, $member->fresh()->name);

        $this->put(route('admin.users.update', $admin->id), [
            'name' => 'Nome alterado',
            'email' => $admin->email,
            'admin_level' => '0',
        ])->assertSessionHasErrors('admin_level');
        $this->assertSame(1, (int) $admin->fresh()->admin_level);
        $this->assertNotSame('Nome alterado', $admin->fresh()->name);
    }

    public function test_non_admin_cannot_change_user_roles(): void
    {
        $member = User::factory()->create(['admin_level' => 0]);
        $target = User::factory()->create(['admin_level' => 0]);

        $this->actingAs($member)
            ->put(route('admin.users.update', $target->id), [
                'name' => $target->name,
                'email' => $target->email,
                'admin_level' => '1',
            ])->assertRedirect('/');

        $this->assertSame(0, (int) $target->fresh()->admin_level);
    }
}
