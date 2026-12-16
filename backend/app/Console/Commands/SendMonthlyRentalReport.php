<?php

namespace App\Console\Commands;

use App\Mail\RentalReport;
use App\Services\Rentals\MonthlyReport;
use App\Services\Rentals\MonthlyReportPdf;
use App\Services\Rentals\ReportRecipient;
use App\Services\Rentals\SpreadsheetExporter;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

class SendMonthlyRentalReport extends Command
{
    protected $signature = 'rentals:mensal {--mes= : AAAA-MM (padrão: mês passado)}';

    protected $description = 'Envia o fechamento do mês: quanto entrou, por imóvel, com PDF e planilhas.';

    public function handle(MonthlyReport $report, MonthlyReportPdf $pdf, SpreadsheetExporter $exporter): int
    {
        $to = ReportRecipient::email();
        $owner = ReportRecipient::owner();
        if (! $to || ! $owner) {
            $this->warn('Sem e-mail (RENTALS_DIGEST_EMAIL) ou sem imóveis: nada enviado.');

            return self::SUCCESS;
        }

        $month = $this->option('mes')
            ? Carbon::createFromFormat('!Y-m', $this->option('mes'))
            : Carbon::today()->subMonthNoOverflow()->startOfMonth();

        $data = $report->build($owner, $month);
        $t = $data['totals'];
        $subject = $data['month_name'].': entrou '.$this->brl($t['received']);

        $xlsx = function ($book) use ($exporter) {
            $path = tempnam(sys_get_temp_dir(), 'rel');
            $exporter->save($book, $path);
            $content = file_get_contents($path);
            @unlink($path);

            return $content;
        };
        $xmime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

        Mail::to($to)->send(new RentalReport($subject, 'mail.monthly-report', ['report' => $data], [
            ['name' => 'alugueis-'.$month->format('Y-m').'.pdf', 'mime' => 'application/pdf', 'content' => $pdf->render($data)],
            ['name' => 'relacao-'.$month->format('Y-m').'.xlsx', 'mime' => $xmime, 'content' => $xlsx($exporter->build($owner, $month))],
            ['name' => 'alugueis-'.$month->year.'.xlsx', 'mime' => $xmime, 'content' => $xlsx($exporter->buildYear($owner, $month->year))],
        ]));

        $this->info("Fechamento de {$data['month_name']} enviado para {$to}.");

        return self::SUCCESS;
    }

    private function brl(float $v): string
    {
        return 'R$ '.number_format($v, 2, ',', '.');
    }
}
