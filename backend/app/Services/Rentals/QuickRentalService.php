<?php

namespace App\Services\Rentals;

use App\Models\Apartment;
use App\Models\Booking;
use App\Models\Payment;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Ações rápidas usadas pela tela simples e pela Alexa: alugar, marcar como vago
 * e registrar recebimento. Cada uma faz uma coisa só e recusa o que pareça engano.
 */
class QuickRentalService
{
    public function __construct(private OccupancyService $occupancy) {}

    /**
     * Lança uma locação direta (fora do Airbnb).
     *
     * $rentalType 'mensal' guarda $value como valor por mês; 'total' converte para
     * diária (valor ÷ dias), para o previsto do mês continuar correto.
     */
    public function rent(
        Apartment $apartment,
        Carbon $checkIn,
        ?Carbon $checkOut,
        ?float $value,
        ?string $tenantName = null,
        string $valueKind = 'mensal',
        ?string $notes = null,
    ): Booking {
        $checkIn = $checkIn->copy()->startOfDay();
        $checkOut = $checkOut?->copy()->startOfDay();

        if ($checkOut && $checkOut->lt($checkIn)) {
            throw ValidationException::withMessages([
                'check_out' => 'A data de saída é antes da entrada.',
            ]);
        }

        $conflict = $this->conflictingBooking($apartment, $checkIn, $checkOut);
        if ($conflict) {
            $ate = $conflict->check_out ? 'até '.$conflict->check_out->format('d/m/Y') : 'sem data de saída';
            throw ValidationException::withMessages([
                'check_in' => "{$apartment->label()} já está alugado nesse período ({$conflict->tenant_name}, {$ate}).",
            ]);
        }

        $rentalType = 'mensal';
        $price = $value;
        if ($valueKind === 'total' && $value !== null) {
            $nights = $checkOut ? (int) $checkIn->diffInDays($checkOut) + 1 : 1;
            $rentalType = 'diaria';
            $price = round($value / $nights, 2);
        }

        return $apartment->bookings()->create([
            'tenant_name' => trim((string) $tenantName) !== '' ? trim($tenantName) : 'Inquilino',
            'check_in' => $checkIn->toDateString(),
            'check_out' => $checkOut?->toDateString(),
            'rental_type' => $rentalType,
            'platform' => 'direto',
            'price_per_period' => $price,
            'notes' => $notes,
        ]);
    }

    /**
     * Encerra a locação em andamento: o último dia ocupado passa a ser ontem.
     */
    public function vacate(Apartment $apartment, ?Carbon $date = null): ?Booking
    {
        $date = ($date ?? Carbon::today())->copy()->startOfDay();
        $current = $apartment->bookings()
            ->where('tenant_name', '!=', Booking::BLOCK_NAME)
            ->get()
            ->first(fn (Booking $b) => $this->occupancy->covers($b, $date));

        if (! $current) {
            return null;
        }

        $lastDay = $date->copy()->subDay();
        if ($lastDay->lt($current->check_in)) {
            // Entrou hoje e saiu hoje: a locação não chegou a acontecer.
            $current->check_out = $current->check_in;
        } else {
            $current->check_out = $lastDay;
        }
        $current->save();

        return $current;
    }

    /**
     * Registra um recebimento no imóvel. Liga à locação do dia quando houver,
     * mas não exige (Airbnb e diárias entram como valor do mês). $extras é a
     * parte de limpeza, água etc., gravada separada do aluguel.
     *
     * @return Payment[] um ou dois lançamentos (aluguel e extras)
     */
    public function registerPayment(
        Apartment $apartment,
        float $amount,
        ?Carbon $paidAt = null,
        ?string $label = null,
        float $extras = 0.0,
        string $source = 'painel',
    ): array {
        $paidAt = ($paidAt ?? Carbon::today())->copy()->startOfDay();
        if ($amount <= 0 && $extras <= 0) {
            throw ValidationException::withMessages(['amount' => 'Informe um valor.']);
        }

        $bookings = $apartment->bookings()
            ->where('tenant_name', '!=', Booking::BLOCK_NAME)
            ->orderByDesc('check_in')
            ->get();
        $booking = $bookings->first(fn (Booking $b) => $this->occupancy->covers($b, $paidAt))
            ?? $bookings->first(fn (Booking $b) => $b->check_in->lte($paidAt) && $b->check_out?->gte($paidAt->copy()->subDays(45)));

        $base = [
            'apartment_id' => $apartment->id,
            'booking_id' => $booking?->id,
            'paid_at' => $paidAt->toDateString(),
            'reference_month' => $paidAt->copy()->startOfMonth()->toDateString(),
            'period_label' => $label ?? ucfirst($paidAt->locale('pt_BR')->isoFormat('MMMM/YYYY')),
            'source' => $source,
        ];

        $out = [];
        if ($amount > 0) {
            $out[] = Payment::create($base + ['amount' => round($amount, 2), 'category' => Payment::ALUGUEL]);
        }
        if ($extras > 0) {
            $out[] = Payment::create($base + ['amount' => round($extras, 2), 'category' => Payment::EXTRAS]);
        }

        return $out;
    }

    /**
     * Troca o hóspede/inquilino de kit (ex.: reserva do anúncio 101 hospedada no 106).
     * Recusa se o kit de destino estiver ocupado em algum dia do período.
     */
    public function move(Booking $booking, Apartment $target): Booking
    {
        $from = $booking->apartment;
        if ($target->id === $from->id) {
            return $booking;
        }
        if ($target->user_id !== $from->user_id) {
            throw ValidationException::withMessages(['apartment_id' => 'Kit de destino inválido.']);
        }

        $conflict = $this->conflictingBooking($target, $booking->check_in, $booking->check_out, $booking->id);
        if ($conflict) {
            $ate = $conflict->check_out ? 'até '.$conflict->check_out->format('d/m') : 'sem data de saída';
            throw ValidationException::withMessages([
                'apartment_id' => "{$target->label()} está ocupado nesse período ({$conflict->tenant_name}, {$ate}).",
            ]);
        }

        if ($booking->platform === 'airbnb' && ! $booking->listing_apartment_id) {
            $booking->listing_apartment_id = $from->id;
        }
        $booking->apartment_id = $target->id;
        $booking->save();

        return $booking->refresh();
    }

    /**
     * Kits livres durante todo o período da reserva (sem contar ela mesma).
     *
     * @return \Illuminate\Support\Collection<int, Apartment>
     */
    public function freeKitsFor(Booking $booking)
    {
        $owner = $booking->apartment->user;

        return $this->occupancy->sortByCode(
            $owner->apartments()->where('id', '!=', $booking->apartment_id)->get()
        )->filter(fn (Apartment $a) => ! $this->conflictingBooking($a, $booking->check_in, $booking->check_out, $booking->id))
            ->values();
    }

    /**
     * Reserva para trocar de kit pela voz: a de hoje, senão a próxima em até 60 dias.
     */
    public function bookingToMove(Apartment $apartment, ?Carbon $date = null): ?Booking
    {
        $date = ($date ?? Carbon::today())->copy()->startOfDay();
        $bookings = $apartment->bookings()
            ->where('tenant_name', '!=', Booking::BLOCK_NAME)
            ->orderBy('check_in')
            ->get();

        return $bookings->first(fn (Booking $b) => $this->occupancy->covers($b, $date))
            ?? $bookings->first(fn (Booking $b) => $b->check_in->gt($date) && $b->check_in->lte($date->copy()->addDays(60)));
    }

    public function conflictingBooking(Apartment $apartment, Carbon $from, ?Carbon $to, ?int $ignoreId = null): ?Booking
    {
        return $apartment->bookings()
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where('tenant_name', '!=', Booking::BLOCK_NAME)
            ->whereDate('check_in', '<=', $to ?? Carbon::create(9999, 12, 31))
            ->where(fn ($q) => $q->whereNull('check_out')->orWhereDate('check_out', '>=', $from))
            ->orderBy('check_in')
            ->first();
    }
}
