<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WharfPayment extends Model
{
    use HasFactory;

    protected $table = 'wharf_payments';

    protected $fillable = [
        'payer_name',
        'payment_type',
        'payment_date',
        'or_number',
        'amount',
        'notes',
    ];

    protected $casts = [
        'payment_date' => 'date',
        'amount' => 'decimal:2',
    ];
}
