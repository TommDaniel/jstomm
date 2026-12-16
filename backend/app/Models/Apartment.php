<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Apartment extends Model
{
    use HasFactory;

    protected $fillable = ['user_id', 'property', 'name', 'code', 'reference_rent', 'address', 'airbnb_ical_url', 'notes'];

    protected $casts = [
        'reference_rent' => 'decimal:2',
    ];

    public const KITNETS = 'Kitnets';

    public function isKitnet(): bool
    {
        return ($this->property ?? self::KITNETS) === self::KITNETS;
    }

    /**
     * Nome curto para a Vó: "Kit 202" no prédio das kitnets, "Andradas 853 · 102"
     * nos outros imóveis, ou o nome cadastrado quando não há número.
     */
    public function label(): string
    {
        if (! $this->code) {
            return $this->name;
        }

        return $this->isKitnet() ? "Kit {$this->code}" : "{$this->property} {$this->code}";
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }
}
