<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Rentals\SpreadsheetImporter;
use Illuminate\Console\Command;

class ImportRentalSpreadsheet extends Command
{
    protected $signature = 'kitnets:importar-planilha
        {arquivo : caminho do .xlsx}
        {--anos=2025,2026 : abas (anos) a importar}
        {--usuario= : e-mail da dona dos imóveis (padrão: primeiro usuário com imóveis)}
        {--aplicar : grava no banco; sem isso só mostra o que faria}';

    protected $description = 'Importa a planilha de aluguéis da Vó (imóveis, locações e recebimentos).';

    public function handle(SpreadsheetImporter $importer): int
    {
        $years = array_map('intval', array_filter(explode(',', (string) $this->option('anos'))));
        $plan = $importer->plan($this->argument('arquivo'), $years);

        $this->info('Imóveis na planilha: '.count($plan['units']));
        $this->table(['Imóvel', 'Inquilino', 'Entrada', 'Saída', 'Contratado', 'Origem'], collect($plan['bookings'])
            ->sortBy(fn ($b) => [$b['unit'], $b['check_in']])
            ->map(fn ($b) => [
                str_replace('|', ' ', $b['unit']),
                mb_strimwidth($b['tenant_name'], 0, 38, '…'),
                $b['check_in'],
                $b['check_out'] ?? 'ocupado',
                $b['price'] !== null ? number_format($b['price'], 2, ',', '.') : '',
                $b['source'],
            ])->values()->all());

        // Conferência: total por mês importado x total da linha de total da planilha.
        foreach ($plan['sheet_totals'] as $year => $totals) {
            $rows = [];
            for ($m = 1; $m <= 12; $m++) {
                $ours = collect($plan['payments'])
                    ->filter(fn ($p) => $p['year'] === $year && (int) substr($p['month'], 5, 2) === $m)
                    ->sum('amount');
                $hers = $totals[$m] ?? 0;
                if ($ours == 0 && $hers == 0) {
                    continue;
                }
                $rows[] = [sprintf('%02d/%d', $m, $year), number_format($hers, 2, ',', '.'), number_format($ours, 2, ',', '.'),
                    abs($ours - $hers) < 0.01 ? 'ok' : number_format($ours - $hers, 2, ',', '.')];
            }
            $this->table(['Mês', 'Total da planilha', 'Importado', 'Diferença'], $rows);
        }

        foreach ($plan['corrections'] as $c) {
            $this->warn('Corrigido: '.$c);
        }
        $extras = collect($plan['payments'])->where('category', 'extras')->sum('amount');
        $this->line('Recebimentos: '.count($plan['payments']).' (extras estimados: R$ '.number_format($extras, 2, ',', '.').')');

        if (! $this->option('aplicar')) {
            $this->warn('Nada foi gravado. Rode com --aplicar para importar.');

            return self::SUCCESS;
        }

        $user = $this->option('usuario')
            ? User::where('email', $this->option('usuario'))->firstOrFail()
            : User::whereHas('apartments')->orderBy('id')->firstOrFail();

        $result = $importer->apply($user, $plan);
        foreach ($result as $k => $v) {
            $this->line(str_pad($k, 30).': '.$v);
        }
        $this->info('Importação concluída.');

        return self::SUCCESS;
    }
}
