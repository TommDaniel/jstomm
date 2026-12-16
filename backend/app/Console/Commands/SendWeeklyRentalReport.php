<?php

namespace App\Console\Commands;

use App\Mail\RentalReport;
use App\Models\Booking;
use App\Services\Rentals\MonthlyReport;
use App\Services\Rentals\MonthlyReportPdf;
use App\Services\Rentals\OccupancyService;
use App\Services\Rentals\ReportRecipient;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

class SendWeeklyRentalReport extends Command
{
    protected $signature = 'rentals:semanal';

    protected $description = 'Envia o relatório da semana: quem entra, quem sai e como estão os imóveis.';

    public function handle(OccupancyService $occupancy, MonthlyReport $report, MonthlyReportPdf $pdf): int
    {
        $to = ReportRecipient::email();
        $owner = ReportRecipient::owner();
        if (! $to || ! $owner) {
            $this->warn('Sem e-mail (RENTALS_DIGEST_EMAIL) ou sem imóveis: nada enviado.');

            return self::SUCCESS;
        }

        $start = Carbon::today();
        $end = $start->copy()->addDays(6);
        $aptIds = $owner->apartments()->pluck('id');

        $moves = fn (string $col) => Booking::with('apartment')
            ->whereIn('apartment_id', $aptIds)
            ->where('tenant_name', '!=', Booking::BLOCK_NAME)
            ->whereDate($col, '>=', $start)
            ->whereDate($col, '<=', $end)
            ->orderBy($col)
            ->get()
            ->map(fn (Booking $b) => [
                'date' => $b->{$col}->toDateString(),
                'label' => $b->apartment->label(),
                'name' => $b->tenant_name,
                'check_out' => $b->check_out?->toDateString(),
                'airbnb' => $b->platform === 'airbnb',
            ])->all();

        $kits = $occupancy->snapshot($owner, $start);
        $data = [
            'start' => $start->toDateString(),
            'end' => $end->toDateString(),
            'entradas' => $moves('check_in'),
            'saidas' => $moves('check_out'),
            'ocupados' => $kits->where('status', OccupancyService::OCUPADO)->values()->all(),
            'vagos' => $kits->where('status', OccupancyService::VAGO)->values()->all(),
        ];

        $n = count($data['entradas']);
        $subject = sprintf('Semana de %s a %s: %d %s, %d %s',
            $start->format('d/m'), $end->format('d/m'),
            $n, $n === 1 ? 'entrada' : 'entradas',
            count($data['saidas']), count($data['saidas']) === 1 ? 'saída' : 'saídas');

        $month = $start->copy()->startOfMonth();
        Mail::to($to)->send(new RentalReport($subject, 'mail.weekly-report', $data, [[
            'name' => 'alugueis-'.$month->format('Y-m').'.pdf',
            'mime' => 'application/pdf',
            'content' => $pdf->render($report->build($owner, $month)),
        ]]));

        $this->info("Relatório semanal enviado para {$to}.");

        return self::SUCCESS;
    }
}
