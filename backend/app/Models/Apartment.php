<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Apartment extends Model
{
    use HasFactory;

    protected $fillable = ['user_id', 'name', 'code', 'reference_rent', 'address', 'airbnb_ical_url', 'notes'];

    protected $casts = [
        'reference_rent' => 'decimal:2',
    ];

    /** Nome curto para a Vó: "Kit 202" quando há número, senão o nome cadastrado. */
    public function label(): string
    {
        return $this->code ? "Kit {$this->code}" : $this->name;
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
