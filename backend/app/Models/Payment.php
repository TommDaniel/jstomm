<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    use HasFactory;

    public const ALUGUEL = 'aluguel';

    public const EXTRAS = 'extras';

    protected $fillable = [
        'apartment_id', 'booking_id', 'amount', 'category', 'paid_at',
        'reference_month', 'period_label', 'source', 'notes',
    ];

    protected $casts = [
        'paid_at' => 'date',
        'reference_month' => 'date',
        'amount' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        // Pagamento lançado numa locação herda o imóvel dela.
        static::saving(function (Payment $p) {
            if (! $p->apartment_id && $p->booking_id) {
                $p->apartment_id = Booking::whereKey($p->booking_id)->value('apartment_id');
            }
        });
    }

    public function apartment(): BelongsTo
    {
        return $this->belongsTo(Apartment::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }
}
