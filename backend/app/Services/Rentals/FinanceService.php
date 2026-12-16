<?php

namespace App\Services\Rentals;

use App\Models\Apartment;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Números do mês, em dois regimes:
 *  - competência ("previsto"): valor contratado proporcional aos dias ocupados no mês;
 *  - caixa ("recebido"): pagamentos com data dentro do mês, separados em
 *    aluguel e extras (limpeza, água…). A diferença compara aluguel x previsto.
 *
 * Valor diário por tipo de locação: mensal = valor / dias do mês, diária = valor,
 * semanal = valor / 7, anual = valor / 365. Reservas sem valor contam na ocupação
 * mas não no previsto, e aparecem em "sem_valor" para a Vó completar.
 */
class FinanceService
{
    public function __construct(private OccupancyService $occupancy) {}

    /**
     * @return array<string, mixed>
     */
    public function month(User $user, Carbon $month): array
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth()->startOfDay();
        $days = $start->daysInMonth;

        $apartments = $this->occupancy->sortByCode(
            $user->apartments()->with(['bookings' => fn ($q) => $q
                ->whereDate('check_in', '<=', $end)
                ->where(fn ($q) => $q->whereNull('check_out')->orWhereDate('check_out', '>=', $start)),
            ])->get()
        );

        $payments = Payment::query()
            ->whereHas('apartment', fn ($q) => $q->where('user_id', $user->id))
            ->whereDate('paid_at', '>=', $start)
            ->whereDate('paid_at', '<=', $end)
            ->get(['apartment_id', 'amount', 'category']);

        $sum = fn (Collection $ps) => round((float) $ps->sum('amount'), 2);
        $receivedByApt = $payments->groupBy('apartment_id')->map($sum);
        $extrasByApt = $payments->where('category', Payment::EXTRAS)->groupBy('apartment_id')->map($sum);

        $rows = $apartments->map(function (Apartment $apt) use ($start, $end, $days, $receivedByApt, $extrasByApt) {
            $occupiedDays = 0;
            $blockedDays = 0;
            $expected = 0.0;
            $withoutValue = 0;

            foreach ($apt->bookings as $b) {
                $nights = $this->overlapDays($b, $start, $end);
                if ($nights === 0) {
                    continue;
                }
                if ($b->isBlock()) {
                    $blockedDays += $nights;

                    continue;
                }
                $occupiedDays += $nights;
                if ($b->price_per_period === null) {
                    $withoutValue++;

                    continue;
                }
                $expected += $this->dailyRate($b, $days) * $nights;
            }

            // Sobreposições (ex.: duas reservas no mesmo dia) não passam do mês.
            $occupiedDays = min($occupiedDays, $days);
            $blockedDays = min($blockedDays, $days - $occupiedDays);
            $expected = round($expected, 2);
            $received = $receivedByApt->get($apt->id, 0.0);
            $extras = $extrasByApt->get($apt->id, 0.0);

            return [
                'id' => $apt->id,
                'property' => $apt->property ?? Apartment::KITNETS,
                'code' => $apt->code,
                'label' => $apt->label(),
                'occupied_days' => $occupiedDays,
                'blocked_days' => $blockedDays,
                'occupancy_rate' => round($occupiedDays / $days, 4),
                'expected' => $expected,
                'received' => $received,
                'received_rent' => round($received - $extras, 2),
                'received_extras' => $extras,
                // Diferença compara só o aluguel com o previsto; extras ficam à parte.
                'balance' => round($received - $extras - $expected, 2),
                'bookings_without_value' => $withoutValue,
            ];
        })->values();

        $units = max($rows->count(), 1);
        $occupied = $rows->sum('occupied_days');

        return [
            'month' => $start->format('Y-m'),
            'days_in_month' => $days,
            'totals' => [
                'units' => $rows->count(),
                'expected' => round($rows->sum('expected'), 2),
                'received' => round($rows->sum('received'), 2),
                'received_rent' => round($rows->sum('received_rent'), 2),
                'received_extras' => round($rows->sum('received_extras'), 2),
                'balance' => round($rows->sum('received_rent') - $rows->sum('expected'), 2),
                'occupied_days' => $occupied,
                'available_days' => $units * $days,
                'occupancy_rate' => round($occupied / ($units * $days), 4),
                'bookings_without_value' => $rows->sum('bookings_without_value'),
            ],
            'apartments' => $rows,
        ];
    }

    /**
     * Série mensal (previsto x recebido x ocupação) terminando em $last.
     *
     * @return array<int, array<string, mixed>>
     */
    public function series(User $user, Carbon $last, int $months = 12): array
    {
        $out = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $m = $last->copy()->startOfMonth()->subMonthsNoOverflow($i);
            $data = $this->month($user, $m);
            $out[] = ['month' => $data['month']] + $data['totals'];
        }

        return $out;
    }

    public function overlapDays(Booking $b, Carbon $start, Carbon $end): int
    {
        $from = $b->check_in->copy()->max($start);
        $to = ($b->check_out ?? $end)->copy()->min($end);

        return $from->gt($to) ? 0 : (int) $from->diffInDays($to) + 1;
    }

    public function dailyRate(Booking $b, int $daysInMonth): float
    {
        $value = (float) $b->price_per_period;

        return match ($b->rental_type) {
            'diaria' => $value,
            'semanal' => $value / 7,
            'anual' => $value / 365,
            default => $value / $daysInMonth,
        };
    }
}
