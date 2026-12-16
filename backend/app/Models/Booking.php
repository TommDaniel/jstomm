<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Booking extends Model
{
    use HasFactory;

    protected $fillable = [
        'apartment_id',
        'listing_apartment_id',
        'tenant_name',
        'tenant_contact',
        'check_in',
        'check_out',
        'rental_type',
        'platform',
        'price_per_period',
        'external_uid',
        'notes',
    ];

    protected $casts = [
        'check_in' => 'date',
        'check_out' => 'date',
        'price_per_period' => 'decimal:2',
    ];

    public const BLOCK_NAME = 'Bloqueado (calendário)';

    public function isBlock(): bool
    {
        return $this->tenant_name === self::BLOCK_NAME;
    }

    public function apartment(): BelongsTo
    {
        return $this->belongsTo(Apartment::class);
    }

    /** Anúncio do Airbnb de origem, quando o hóspede foi colocado em outro kit. */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Apartment::class, 'listing_apartment_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function totalPaid(): float
    {
        return (float) $this->payments()->sum('amount');
    }
}
