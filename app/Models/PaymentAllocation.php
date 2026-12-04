<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentAllocation extends Model
{
    protected $fillable = [
        'payment_id',
        'applied_year',
        'applied_month',
        'amount',
    ];

    protected $casts = [
        'applied_year' => 'integer',
        'applied_month' => 'integer',
        'amount' => 'decimal:2',
    ];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payments::class);
    }
}
