<?php

namespace App\Services\Rentals;

use Dompdf\Dompdf;
use Dompdf\Options;

/** PDF da relação do mês (A4 deitado, pronto para imprimir). */
class MonthlyReportPdf
{
    /** @param  array<string, mixed>  $report  saída de MonthlyReport::build */
    public function render(array $report): string
    {
        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $options->set('tempDir', sys_get_temp_dir());
        $options->set('fontCache', sys_get_temp_dir());

        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('reports.month', ['report' => $report])->render(), 'UTF-8');
        $pdf->setPaper('A4', 'landscape');
        $pdf->render();

        return $pdf->output();
    }
}
