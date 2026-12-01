<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WharfPaymentMultipleTypesTest extends TestCase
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
            $table->string('username')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->string('role')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('wharf_payments', function (Blueprint $table) {
            $table->id();
            $table->string('payer_name');
            $table->string('payment_type', 100);
            $table->date('payment_date');
            $table->string('or_number', 100);
            $table->decimal('amount', 12, 2);
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function test_staff_can_record_multiple_payment_types_with_individual_amounts(): void
    {
        $this->actingAs($this->makeStaff(), 'sanctum')
            ->postJson('/api/staff/wharf-payments', [
                'payer_name' => 'Rosania',
                'payment_date' => now()->toDateString(),
                'or_number' => 'OR-4699913',
                'items' => [
                    ['payment_type' => 'Berthing fee', 'amount' => 250, 'notes' => 'Berthing at north pier'],
                    ['payment_type' => 'Docking fee', 'amount' => 125.50, 'notes' => 'Two-hour docking'],
                ],
            ])
            ->assertCreated()
            ->assertJsonCount(2, 'payments')
            ->assertJsonPath('payments.0.payment_type', 'Berthing fee')
            ->assertJsonPath('payments.0.amount', '250.00')
            ->assertJsonPath('payments.0.notes', 'Berthing at north pier')
            ->assertJsonPath('payments.1.payment_type', 'Docking fee')
            ->assertJsonPath('payments.1.amount', '125.50')
            ->assertJsonPath('payments.1.notes', 'Two-hour docking');

        $this->assertDatabaseCount('wharf_payments', 2);
        $this->assertDatabaseHas('wharf_payments', [
            'payer_name' => 'Rosania',
            'payment_type' => 'Berthing fee',
            'amount' => 250,
            'notes' => 'Berthing at north pier',
        ]);
        $this->assertDatabaseHas('wharf_payments', [
            'payer_name' => 'Rosania',
            'payment_type' => 'Docking fee',
            'amount' => 125.50,
            'notes' => 'Two-hour docking',
        ]);
    }

    private function makeStaff(): User
    {
        return new User([
            'username' => 'wharf-staff',
            'email' => 'wharf-staff@example.com',
            'password' => 'password123',
            'role' => 'staff',
        ]);
    }
}
