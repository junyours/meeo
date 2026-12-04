<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->unsignedSmallInteger('applied_year');
            $table->unsignedTinyInteger('applied_month');
            $table->decimal('amount', 10, 2);
            $table->timestamps();

            $table->unique(['payment_id', 'applied_year', 'applied_month']);
            $table->index(['applied_year', 'applied_month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_allocations');
    }
};
