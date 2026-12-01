<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CollectorAccountRoleUpdateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('username');
            $table->string('email');
            $table->string('password');
            $table->string('role');
            $table->rememberToken();
            $table->timestamps();
        });
    }

    public function test_admin_can_update_a_managed_account_role(): void
    {
        $account = User::create([
            'username' => 'collector-user',
            'email' => 'collector@example.com',
            'password' => 'password123',
            'role' => 'collector',
        ]);

        $this->actingAs($this->makeAdmin(), 'sanctum')
            ->putJson("/api/admin/collector-accounts/{$account->id}/role", [
                'role' => 'staff',
            ])
            ->assertOk()
            ->assertJsonPath('user.role', 'staff');

        $this->assertSame('staff', $account->fresh()->role);
    }

    public function test_role_update_rejects_roles_outside_account_management(): void
    {
        $account = User::create([
            'username' => 'collector-user',
            'email' => 'collector@example.com',
            'password' => 'password123',
            'role' => 'collector',
        ]);

        $this->actingAs($this->makeAdmin(), 'sanctum')
            ->putJson("/api/admin/collector-accounts/{$account->id}/role", [
                'role' => 'admin',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');

        $this->assertSame('collector', $account->fresh()->role);
    }

    private function makeAdmin(): User
    {
        return new User([
            'username' => 'admin-user',
            'email' => 'admin@example.com',
            'password' => 'password123',
            'role' => 'admin',
        ]);
    }
}
