<?php

namespace App\Console\Commands;

use App\Mail\DailyRentalDigest;
use App\Models\Booking;
use App\Services\Rentals\FinanceService;
use App\Services\Rentals\OccupancyService;
use App\Services\Rentals\ReportRecipient;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

class SendRentalDigest extends Command
{
    protected $signature = 'rentals:digest';

    protected $description = 'Envia o resumo diário de locações para o email configurado.';

    public function handle(OccupancyService $occupancy, FinanceService $finance): int
    {
        $to = config('services.rentals.digest_email') ?: env('RENTALS_DIGEST_EMAIL');
        if (! $to) {
            $this->warn('RENTALS_DIGEST_EMAIL não configurado — pulando envio.');

            return self::SUCCESS;
        }

        $today = Carbon::today();
        $nextWeek = Carbon::today()->addDays(7);
        $overdueThreshold = Carbon::today()->subDays(35);
        $owner = ReportRecipient::owner();
        $aptIds = $owner ? $owner->apartments()->pluck('id') : collect();

        $checkInsToday = Booking::with('apartment')
            ->whereIn('apartment_id', $aptIds)
            ->where('tenant_name', '!=', Booking::BLOCK_NAME)
            ->whereDate('check_in', $today)
            ->get()
            ->map(fn ($b) => [
                'tenant_name' => $b->tenant_name,
                'apartment' => $b->apartment->label(),
                'check_out' => $b->check_out?->format('d/m'),
                'airbnb' => $b->platform === 'airbnb',
                'price' => $b->price_per_period,
                'rental_type' => $b->rental_type,
            ])
            ->all();

        $checkOutsToday = Booking::with('apartment')
            ->whereIn('apartment_id', $aptIds)
            ->where('tenant_name', '!=', Booking::BLOCK_NAME)
            ->whereDate('check_out', $today)
            ->get()
            ->map(fn ($b) => [
                'tenant_name' => $b->tenant_name,
                'apartment' => $b->apartment->label(),
            ])
            ->all();

        $upcomingCheckIns = Booking::with('apartment')
            ->whereIn('apartment_id', $aptIds)
            ->where('tenant_name', '!=', Booking::BLOCK_NAME)
            ->whereDate('check_in', '>', $today)
            ->whereDate('check_in', '<=', $nextWeek)
            ->orderBy('check_in')
            ->get()
            ->map(fn ($b) => [
                'tenant_name' => $b->tenant_name,
                'apartment' => $b->apartment->label(),
                'check_in' => $b->check_in->format('d/m'),
            ])
            ->all();

        // Monthly bookings active today whose latest payment is older than 35 days
        // (or that have no payments at all).
        $overduePayments = Booking::with(['apartment', 'payments' => fn ($q) => $q->latest('paid_at')])
            ->whereIn('apartment_id', $aptIds)
            ->where('rental_type', 'mensal')
            ->whereDate('check_in', '<=', $today)
            ->where(function ($q) use ($today) {
                $q->whereNull('check_out')->orWhereDate('check_out', '>=', $today);
            })
            ->get()
            ->filter(function ($b) use ($overdueThreshold) {
                $last = $b->payments->first();

                return ! $last || $last->paid_at->lt($overdueThreshold);
            })
            ->map(fn ($b) => [
                'tenant_name' => $b->tenant_name,
                'apartment' => $b->apartment->label(),
                'last_paid' => $b->payments->first()?->paid_at->format('d/m/Y'),
            ])
            ->values()
            ->all();

        $kits = $owner ? $occupancy->snapshot($owner, $today) : collect();
        $ocupados = $kits->where('status', OccupancyService::OCUPADO)->values();
        $vagos = $kits->where('status', OccupancyService::VAGO)->values();
        $bloqueados = $kits->where('status', OccupancyService::BLOQUEADO)->values();
        $leavingSoon = $ocupados
            ->filter(fn ($k) => $k['until'] && Carbon::parse($k['until'])->lte($nextWeek))
            ->sortBy('until')
            ->values()
            ->all();

        $month = $owner ? $finance->month($owner, $today->copy()->startOfMonth()) : null;

        Mail::to($to)->send(new DailyRentalDigest([
            'checkInsToday' => $checkInsToday,
            'checkOutsToday' => $checkOutsToday,
            'upcomingCheckIns' => $upcomingCheckIns,
            'overduePayments' => $overduePayments,
            'ocupados' => $ocupados->all(),
            'vagos' => $vagos->all(),
            'bloqueados' => $bloqueados->all(),
            'leavingSoon' => $leavingSoon,
            'month' => $month,
            'panelUrl' => rtrim((string) config('app.url'), '/').'/kitnets',
        ]));

        $this->info("Digest enviado para {$to}.");

        return self::SUCCESS;
    }
}
