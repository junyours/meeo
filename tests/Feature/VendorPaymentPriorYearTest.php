<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VendorPaymentPriorYearTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_only_returns_balances_for_a_past_year(): void
    {
        Sanctum::actingAs(new User);
        Carbon::setTestNow('2026-12-03 10:00:00');

        $this->getJson('/api/vendor-payments/prior-year-balances/1?year=2026')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('year');
    }

    public function test_a_past_year_payment_must_be_applied_to_an_earlier_year_than_its_payment_date(): void
    {
        Sanctum::actingAs(new User);
        Carbon::setTestNow('2026-12-03 10:00:00');

        $this->postJson('/api/vendor-payments/prior-year-payments/1', [
            'applied_year' => 2026,
            'rental_ids' => [1],
            'or_number' => 'OR-123',
            'payment_date' => '2026-12-03',
            'amount' => 100,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('applied_year');
    }

    public function test_a_past_year_payment_cannot_be_recorded_with_a_future_payment_date(): void
    {
        Sanctum::actingAs(new User);
        Carbon::setTestNow('2026-12-03 10:00:00');

        $this->postJson('/api/vendor-payments/prior-year-payments/1', [
            'applied_year' => 2025,
            'rental_ids' => [1],
            'or_number' => 'OR-123',
            'payment_date' => '2026-12-04',
            'amount' => 100,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_date');
    }

    public function test_a_past_year_payment_requires_at_least_one_selected_rental(): void
    {
        Sanctum::actingAs(new User);
        Carbon::setTestNow('2026-12-03 10:00:00');

        $this->postJson('/api/vendor-payments/prior-year-payments/1', [
            'applied_year' => 2025,
            'rental_ids' => [],
            'or_number' => 'OR-123',
            'payment_date' => '2026-12-03',
            'amount' => 100,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rental_ids');
    }
}
