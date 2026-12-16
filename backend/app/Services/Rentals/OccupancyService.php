<?php

namespace App\Services\Rentals;

use App\Models\Apartment;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Situação de cada kit numa data: ocupado, vago ou bloqueado.
 *
 * Convenção de datas: check_in e check_out são inclusivos. Um kit "alugado até
 * dia 20" está ocupado no dia 20 e vago no dia 21. Reservas sem check_out são
 * contratos em aberto e ocupam o kit até alguém marcar a saída.
 */
class OccupancyService
{
    public const OCUPADO = 'ocupado';

    public const VAGO = 'vago';

    public const BLOQUEADO = 'bloqueado';

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function snapshot(User $user, ?Carbon $date = null): Collection
    {
        $date = ($date ?? Carbon::today())->copy()->startOfDay();

        $apartments = $user->apartments()
            ->with(['bookings' => fn ($q) => $q->orderBy('check_in')->with('listing:id,code,name')])
            ->get();

        return $this->sortByCode($apartments)
            ->map(fn (Apartment $apt) => $this->statusOf($apt, $date))
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    public function statusOf(Apartment $apartment, Carbon $date): array
    {
        $bookings = $apartment->relationLoaded('bookings')
            ? $apartment->bookings
            : $apartment->bookings()->orderBy('check_in')->get();

        $current = $bookings
            ->filter(fn (Booking $b) => $this->covers($b, $date))
            // Locação real vence bloqueio de calendário quando os dois se sobrepõem.
            ->sortBy(fn (Booking $b) => $b->isBlock() ? 1 : 0)
            ->first();

        $next = $bookings
            ->filter(fn (Booking $b) => $b->check_in->gt($date) && ! $b->isBlock())
            ->sortBy('check_in')
            ->first();

        $lastEnded = $bookings
            ->filter(fn (Booking $b) => $b->check_out && $b->check_out->lt($date) && ! $b->isBlock())
            ->sortByDesc('check_out')
            ->first();

        $status = match (true) {
            $current === null => self::VAGO,
            $current->isBlock() => self::BLOQUEADO,
            default => self::OCUPADO,
        };

        return [
            'id' => $apartment->id,
            'property' => $apartment->property ?? Apartment::KITNETS,
            'code' => $apartment->code,
            'name' => $apartment->name,
            'label' => $apartment->label(),
            'floor' => $apartment->isKitnet() ? $this->floorOf($apartment->code) : null,
            'reference_rent' => $apartment->reference_rent !== null ? (float) $apartment->reference_rent : null,
            'is_airbnb' => (bool) $apartment->airbnb_ical_url,
            'status' => $status,
            'booking' => $current && ! $current->isBlock() ? $this->bookingSummary($current) : null,
            'until' => $current?->check_out?->toDateString(),
            'vacant_since' => $status === self::VAGO && $lastEnded
                ? $lastEnded->check_out->copy()->addDay()->toDateString()
                : null,
            'next_booking' => $next ? $this->bookingSummary($next) : null,
        ];
    }

    /** "Kit 202" da Alexa: por padrão procura no prédio das kitnets. */
    public function findByCode(User $user, string $code, string $property = Apartment::KITNETS): ?Apartment
    {
        return $user->apartments()->where('property', $property)->where('code', trim($code))->first();
    }

    public function covers(Booking $booking, Carbon $date): bool
    {
        if ($booking->check_in->gt($date)) {
            return false;
        }

        return $booking->check_out === null || $booking->check_out->gte($date);
    }

    /**
     * @param  Collection<int, Apartment>  $apartments
     * @return Collection<int, Apartment>
     */
    public function sortByCode(Collection $apartments): Collection
    {
        // Kitnets primeiro; depois os outros imóveis em ordem alfabética.
        return $apartments->sortBy(fn (Apartment $a) => [
            $a->isKitnet() ? '0' : '1'.mb_strtolower((string) $a->property),
            $a->code === null ? 1 : 0,
            str_pad((string) $a->code, 6, '0', STR_PAD_LEFT),
            mb_strtolower($a->name),
        ])->values();
    }

    private function floorOf(?string $code): ?int
    {
        if ($code === null || ! preg_match('/^\d{3,4}$/', $code)) {
            return null;
        }

        return intdiv((int) $code, 100);
    }

    /**
     * @return array<string, mixed>
     */
    private function bookingSummary(Booking $b): array
    {
        return [
            'id' => $b->id,
            'tenant_name' => $b->tenant_name,
            'check_in' => $b->check_in->toDateString(),
            'check_out' => $b->check_out?->toDateString(),
            'rental_type' => $b->rental_type,
            'platform' => $b->platform,
            'price_per_period' => $b->price_per_period !== null ? (float) $b->price_per_period : null,
            // Quando o hóspede do Airbnb está num kit diferente do anúncio.
            'listing' => $b->listing_apartment_id && $b->listing_apartment_id !== $b->apartment_id && $b->listing
                ? $b->listing->label()
                : null,
        ];
    }
}
