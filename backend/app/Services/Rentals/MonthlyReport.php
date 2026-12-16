<?php

namespace App\Services\Rentals;

use App\Models\Apartment;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * "Relação do mês": cada imóvel com quem esteve nele no mês, contrato, dias
 * ocupados e quanto entrou (aluguel e extras). Base do PDF, da aba do Excel
 * e do e-mail mensal.
 */
class MonthlyReport
{
    public function __construct(
        private FinanceService $finance,
        private OccupancyService $occupancy,
    ) {}

    /** @return array<string, mixed> */
    public function build(User $user, Carbon $month): array
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth()->startOfDay();
        $fin = $this->finance->month($user, $start);
        $finById = collect($fin['apartments'])->keyBy('id');

        $apartments = $this->occupancy->sortByCode($user->apartments()->with(['bookings' => fn ($q) => $q
            ->where('tenant_name', '!=', Booking::BLOCK_NAME)
            ->whereDate('check_in', '<=', $end)
            ->where(fn ($q) => $q->whereNull('check_out')->orWhereDate('check_out', '>=', $start))
            ->orderBy('check_in'),
        ])->get());

        $rows = $apartments->map(function (Apartment $apt) use ($finById, $start, $end) {
            $f = $finById->get($apt->id, []);
            $bookings = $apt->bookings;
            $airbnb = $bookings->where('platform', 'airbnb');
            $direct = $bookings->where('platform', '!=', 'airbnb');

            $tenants = $direct->map(fn (Booking $b) => [
                'name' => $b->tenant_name,
                'check_in' => $b->check_in->toDateString(),
                'check_out' => $b->check_out?->toDateString(),
                'entered_this_month' => $b->check_in->between($start, $end),
                'left_this_month' => $b->check_out !== null && $b->check_out->between($start, $end),
                'contract' => $b->rental_type === 'mensal' && $b->price_per_period !== null ? (float) $b->price_per_period : null,
            ])->values()->all();

            $rentReceived = (float) ($f['received_rent'] ?? 0);
            $occupied = (int) ($f['occupied_days'] ?? 0);

            return [
                'id' => $apt->id,
                'property' => $apt->property ?? Apartment::KITNETS,
                'code' => $apt->code,
                'label' => $apt->label(),
                'tenants' => $tenants,
                'airbnb_stays' => $airbnb->count(),
                'occupied_days' => $occupied,
                'contract' => collect($tenants)->pluck('contract')->filter()->last()
                    ?? ($apt->reference_rent !== null ? (float) $apt->reference_rent : null),
                'expected' => (float) ($f['expected'] ?? 0),
                'received_rent' => $rentReceived,
                'received_extras' => (float) ($f['received_extras'] ?? 0),
                'received' => (float) ($f['received'] ?? 0),
                // Teve inquilino mensal no mês e não entrou aluguel.
                'unpaid' => $occupied > 0 && $rentReceived <= 0 && $direct->where('rental_type', 'mensal')->isNotEmpty(),
            ];
        })->values();

        $prev = $this->finance->month($user, $start->copy()->subMonthNoOverflow())['totals'];
        $lastYear = $this->finance->month($user, $start->copy()->subYear())['totals'];

        return [
            'month' => $start->format('Y-m'),
            'month_name' => ucfirst($start->copy()->locale('pt_BR')->isoFormat('MMMM [de] YYYY')),
            'totals' => $fin['totals'],
            'previous' => ['month_name' => $this->name($start->copy()->subMonthNoOverflow()), 'received' => $prev['received']],
            'last_year' => ['month_name' => $this->name($start->copy()->subYear()), 'received' => $lastYear['received']],
            'groups' => $this->group($rows),
            'rows' => $rows->all(),
            'unpaid' => $rows->where('unpaid', true)->values()->all(),
            'entered' => $this->moves($rows, 'entered_this_month'),
            'left' => $this->moves($rows, 'left_this_month'),
        ];
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function group(Collection $rows): array
    {
        return $rows->groupBy('property')->map(fn ($g) => $g->values()->all())->all();
    }

    /** @return array<int, array{label: string, name: string, date: ?string}> */
    private function moves(Collection $rows, string $flag): array
    {
        return $rows->flatMap(fn ($r) => collect($r['tenants'])->filter(fn ($t) => $t[$flag])->map(fn ($t) => [
            'label' => $r['label'],
            'name' => $t['name'],
            'date' => $flag === 'entered_this_month' ? $t['check_in'] : $t['check_out'],
        ]))->sortBy('date')->values()->all();
    }

    private function name(Carbon $m): string
    {
        return $m->copy()->locale('pt_BR')->isoFormat('MMMM [de] YYYY');
    }
}
