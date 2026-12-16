<?php

namespace App\Services\Rentals;

use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Planilha para a Vó (contadora): totais com fórmulas, datas e moeda como
 * valores de verdade (dá para somar e filtrar), cabeçalho congelado e filtro.
 */
class SpreadsheetExporter
{
    private const MONEY = '"R$" #,##0.00;[Red]-"R$" #,##0.00';

    private const DATE = 'dd/mm/yyyy';

    private const PERCENT = '0.0%';

    private const HEADER_BG = 'FF1F3A2E';

    private const STATUS_LABEL = [
        OccupancyService::OCUPADO => 'Ocupado',
        OccupancyService::VAGO => 'Vago',
        OccupancyService::BLOQUEADO => 'Bloqueado (Airbnb)',
    ];

    private const TYPE_LABEL = [
        'diaria' => 'Diária', 'semanal' => 'Semanal', 'mensal' => 'Mensal', 'anual' => 'Anual',
    ];

    public function __construct(
        private OccupancyService $occupancy,
        private FinanceService $finance,
        private MonthlyReport $report,
    ) {}

    /** Planilha do ano no formato da Vó: aluguéis por mês e, à parte, os extras. */
    public function buildYear(User $user, int $year): Spreadsheet
    {
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('jstomm.com')->setTitle("Aluguéis {$year}");
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);

        $this->sheetYearGrid($book->getActiveSheet(), $user, $year, null);
        $this->sheetYearGrid($book->createSheet(), $user, $year, Payment::EXTRAS);
        $book->setActiveSheetIndex(0);

        return $book;
    }

    public function build(User $user, Carbon $month): Spreadsheet
    {
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('jstomm.com')->setTitle('Controle de kitnets');
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);

        $this->sheetRelation($book->getActiveSheet(), $user, $month);
        $this->sheetToday($book->createSheet(), $user);
        $this->sheetMonthByKit($book->createSheet(), $user, $month);
        $this->sheetMonthlySummary($book->createSheet(), $user, $month);
        $this->sheetBookings($book->createSheet(), $user, $month);
        $this->sheetPayments($book->createSheet(), $user, $month);

        $book->setActiveSheetIndex(0);

        return $book;
    }

    public function save(Spreadsheet $book, string $path): void
    {
        (new Xlsx($book))->save($path);
    }

    private function sheetToday(Worksheet $s, User $user): void
    {
        $today = Carbon::today();
        $s->setTitle('Situação hoje');
        $this->title($s, 'Situação dos kits em '.$today->format('d/m/Y'), 8);

        $this->header($s, 3, ['Imóvel', 'Situação', 'Inquilino', 'Entrada', 'Saída', 'Valor', 'Vago desde', 'Próxima entrada']);
        $row = 4;
        foreach ($this->occupancy->snapshot($user, $today) as $k) {
            $b = $k['booking'];
            $s->fromArray([
                $k['label'],
                self::STATUS_LABEL[$k['status']],
                $b['tenant_name'] ?? null,
                $this->date($b['check_in'] ?? null),
                $this->date($b['check_out'] ?? null),
                $b['price_per_period'] ?? null,
                $this->date($k['vacant_since']),
                $this->date($k['next_booking']['check_in'] ?? null),
            ], null, "A{$row}", true);
            $color = match ($k['status']) {
                OccupancyService::VAGO => 'FFE3F1E5',
                OccupancyService::BLOQUEADO => 'FFEFEFEF',
                default => null,
            };
            if ($color) {
                $s->getStyle("B{$row}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($color);
            }
            $row++;
        }
        $last = $row - 1;
        $this->formats($s, 4, $last, dates: ['D', 'E', 'G', 'H'], money: ['F']);

        $row++;
        $s->setCellValue("A{$row}", 'Ocupados');
        $s->setCellValue("B{$row}", "=COUNTIF(B4:B{$last},\"Ocupado\")");
        $s->setCellValue('A'.($row + 1), 'Vagos');
        $s->setCellValue('B'.($row + 1), "=COUNTIF(B4:B{$last},\"Vago\")");
        $s->getStyle("A{$row}:A".($row + 1))->getFont()->setBold(true);

        $this->finish($s, "A3:H{$last}");
    }

    private function sheetMonthByKit(Worksheet $s, User $user, Carbon $month): void
    {
        $data = $this->finance->month($user, $month);
        $s->setTitle('Mês por imóvel');
        $this->title($s, 'Resultado de '.$this->monthName($month).' por imóvel', 7);
        $s->setCellValue('A2', 'Previsto = valor contratado proporcional aos dias ocupados (competência). Recebido = aluguel lançado no mês (caixa); extras à parte.');
        $s->mergeCells('A2:H2');
        $s->getStyle('A2')->getFont()->setItalic(true)->setSize(9);

        $this->header($s, 3, ['Imóvel', 'Dias ocupados', 'Dias no mês', 'Ocupação', 'Previsto', 'Recebido (aluguel)', 'Diferença', 'Extras']);
        $row = 4;
        foreach ($data['apartments'] as $a) {
            $s->fromArray([$a['label'], $a['occupied_days'], $data['days_in_month']], null, "A{$row}", true);
            $s->setCellValue("D{$row}", "=IF(C{$row}=0,0,B{$row}/C{$row})");
            $s->setCellValue("E{$row}", $a['expected']);
            $s->setCellValue("F{$row}", $a['received_rent']);
            $s->setCellValue("G{$row}", "=F{$row}-E{$row}");
            $s->setCellValue("H{$row}", $a['received_extras']);
            $row++;
        }
        $last = $row - 1;
        $s->setCellValue("A{$row}", 'Total');
        foreach (['B', 'C', 'E', 'F', 'G', 'H'] as $col) {
            $s->setCellValue("{$col}{$row}", "=SUM({$col}4:{$col}{$last})");
        }
        $s->setCellValue("D{$row}", "=IF(C{$row}=0,0,B{$row}/C{$row})");
        $this->totalRow($s, "A{$row}:H{$row}");
        $this->formats($s, 4, $row, money: ['E', 'F', 'G', 'H'], percent: ['D']);

        $this->finish($s, "A3:H{$last}");
    }

    private function sheetMonthlySummary(Worksheet $s, User $user, Carbon $month): void
    {
        $s->setTitle('Resumo 12 meses');
        $this->title($s, 'Resumo mensal — últimos 12 meses', 6);
        $this->header($s, 3, ['Mês', 'Previsto', 'Recebido', 'Diferença', 'Ocupação', 'Dias ocupados']);
        $row = 4;
        foreach ($this->finance->series($user, $month, 12) as $m) {
            $date = Carbon::createFromFormat('Y-m-d', $m['month'].'-01');
            $s->setCellValue("A{$row}", ExcelDate::PHPToExcel($date->toDateTime()));
            $s->setCellValue("B{$row}", $m['expected']);
            $s->setCellValue("C{$row}", $m['received']);
            $s->setCellValue("D{$row}", "=C{$row}-B{$row}");
            $s->setCellValue("E{$row}", $m['occupancy_rate']);
            $s->setCellValue("F{$row}", $m['occupied_days']);
            $row++;
        }
        $last = $row - 1;
        $s->setCellValue("A{$row}", 'Total');
        foreach (['B', 'C', 'D', 'F'] as $col) {
            $s->setCellValue("{$col}{$row}", "=SUM({$col}4:{$col}{$last})");
        }
        $s->setCellValue("E{$row}", "=AVERAGE(E4:E{$last})");
        $this->totalRow($s, "A{$row}:F{$row}");
        $s->getStyle("A4:A{$last}")->getNumberFormat()->setFormatCode('mmm/yyyy');
        $this->formats($s, 4, $row, money: ['B', 'C', 'D'], percent: ['E']);

        $this->finish($s, "A3:F{$last}");
    }

    private function sheetBookings(Worksheet $s, User $user, Carbon $month): void
    {
        $from = $month->copy()->startOfMonth()->subMonthsNoOverflow(11);
        $to = $month->copy()->endOfMonth();
        $s->setTitle('Locações');
        $this->title($s, 'Locações de '.$from->format('m/Y').' a '.$to->format('m/Y').' (sem bloqueios do Airbnb)', 9);
        $this->header($s, 3, ['Imóvel', 'Inquilino', 'Contato', 'Entrada', 'Saída', 'Tipo', 'Origem', 'Valor do período', 'Total recebido']);

        $bookings = Booking::query()
            ->whereHas('apartment', fn ($q) => $q->where('user_id', $user->id))
            ->where('tenant_name', '!=', Booking::BLOCK_NAME)
            ->whereDate('check_in', '<=', $to)
            ->where(fn ($q) => $q->whereNull('check_out')->orWhereDate('check_out', '>=', $from))
            ->with('apartment')
            ->withSum('payments', 'amount')
            ->orderBy('check_in')
            ->get();

        $row = 4;
        foreach ($bookings as $b) {
            $s->fromArray([
                $b->apartment->label(),
                $b->tenant_name,
                $b->tenant_contact,
                $this->date($b->check_in),
                $this->date($b->check_out),
                self::TYPE_LABEL[$b->rental_type] ?? $b->rental_type,
                $b->platform === 'airbnb' ? 'Airbnb' : 'Direto',
                $b->price_per_period !== null ? (float) $b->price_per_period : null,
                (float) ($b->payments_sum_amount ?? 0),
            ], null, "A{$row}", true);
            $row++;
        }
        $last = max($row - 1, 4);
        $this->formats($s, 4, $last, dates: ['D', 'E'], money: ['H', 'I']);
        $this->finish($s, "A3:I{$last}");
    }

    private function sheetPayments(Worksheet $s, User $user, Carbon $month): void
    {
        $from = $month->copy()->startOfMonth()->subMonthsNoOverflow(11);
        $to = $month->copy()->endOfMonth();
        $s->setTitle('Recebimentos');
        $this->title($s, 'Recebimentos de '.$from->format('m/Y').' a '.$to->format('m/Y'), 5);
        $this->header($s, 3, ['Data', 'Imóvel', 'Inquilino', 'Referente a', 'Tipo', 'Valor']);

        $payments = Payment::query()
            ->whereHas('apartment', fn ($q) => $q->where('user_id', $user->id))
            ->whereDate('paid_at', '>=', $from)
            ->whereDate('paid_at', '<=', $to)
            ->with(['apartment', 'booking'])
            ->orderBy('paid_at')
            ->get();

        $row = 4;
        foreach ($payments as $p) {
            $s->fromArray([
                $this->date($p->paid_at),
                $p->apartment->label(),
                $p->booking?->tenant_name,
                $p->period_label,
                $p->category === Payment::EXTRAS ? 'Extras' : 'Aluguel',
                (float) $p->amount,
            ], null, "A{$row}", true);
            $row++;
        }
        $last = max($row - 1, 4);
        $s->setCellValue("E{$row}", 'Total');
        $s->setCellValue("F{$row}", "=SUM(F4:F{$last})");
        $this->totalRow($s, "A{$row}:F{$row}");
        $this->formats($s, 4, $row, dates: ['A'], money: ['F']);
        $this->finish($s, "A3:F{$last}");
    }

    /** Mesma relação do PDF: imóvel, inquilino no mês, contrato, dias, aluguel e extras. */
    private function sheetRelation(Worksheet $s, User $user, Carbon $month): void
    {
        $r = $this->report->build($user, $month);
        $s->setTitle('Relação do mês');
        $this->title($s, 'Aluguéis — '.$r['month_name'], 9);
        $this->header($s, 3, ['Imóvel', 'Nº', 'Inquilino no mês', 'Entrada', 'Saída', 'Contratado', 'Dias ocupados', 'Aluguel recebido', 'Extras']);

        $row = 4;
        foreach ($r['rows'] as $a) {
            $last = $a['tenants'] ? end($a['tenants']) : null;
            $who = collect($a['tenants'])->pluck('name')->join(' / ');
            if ($a['airbnb_stays']) {
                $who = trim($who.($who ? ' / ' : '').'Airbnb: '.$a['airbnb_stays'].' reserva(s)');
            }
            if ($who === '') {
                $who = $a['received'] > 0 ? 'Diárias' : 'Vago';
            }
            $s->setCellValue("A{$row}", $a['property']);
            $s->setCellValueExplicit("B{$row}", (string) ($a['code'] ?? ''), DataType::TYPE_STRING);
            $s->setCellValue("C{$row}", $who.($a['unpaid'] ? ' (sem pagamento)' : ''));
            $s->setCellValue("D{$row}", $this->date($last['check_in'] ?? null));
            $s->setCellValue("E{$row}", $last ? ($last['check_out'] ? $this->date($last['check_out']) : 'sem data') : null);
            $s->setCellValue("F{$row}", $a['contract']);
            $s->setCellValue("G{$row}", $a['occupied_days']);
            $s->setCellValue("H{$row}", $a['received_rent']);
            $s->setCellValue("I{$row}", $a['received_extras']);
            $row++;
        }
        $last = max($row - 1, 4);
        $s->setCellValue("A{$row}", 'Total');
        foreach (['H', 'I'] as $c) {
            $s->setCellValue("{$c}{$row}", "=SUM({$c}4:{$c}{$last})");
        }
        $s->setCellValue('G'.($row + 1), 'Total que entrou');
        $s->setCellValue('H'.($row + 1), "=H{$row}+I{$row}");
        $this->totalRow($s, "A{$row}:I{$row}");
        $s->getStyle('G'.($row + 1).':H'.($row + 1))->getFont()->setBold(true);
        $this->formats($s, 4, $row + 1, dates: ['D', 'E'], money: ['F', 'H', 'I']);
        $this->finish($s, "A3:I{$last}");
    }

    /**
     * No formato da planilha da Vó: uma linha por imóvel, recebido em cada mês
     * e total da linha somando só os meses. Com $category = extras, só a parte
     * de limpeza/água etc.
     */
    private function sheetYearGrid(Worksheet $s, User $user, int $year, ?string $category): void
    {
        $isExtras = $category === Payment::EXTRAS;
        $s->setTitle($isExtras ? "Extras {$year}" : "Aluguéis {$year}");
        $this->title($s, $isExtras
            ? "Extras recebidos em {$year} (limpeza, água, luz…)"
            : "Aluguéis {$year} — recebido por mês (aluguel + extras)", 18);

        $months = ['Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];
        $this->header($s, 3, ['Imóvel', 'Nº', 'Inquilino', 'Início', 'Vlr contratado', ...$months, 'Total']);

        $start = Carbon::create($year, 1, 1);
        $end = Carbon::create($year, 12, 31);
        $apartments = $this->occupancy->sortByCode($user->apartments()->get());

        $sums = Payment::query()
            ->whereIn('apartment_id', $apartments->pluck('id'))
            ->whereDate('paid_at', '>=', $start)
            ->whereDate('paid_at', '<=', $end)
            ->when($category, fn ($q) => $q->where('category', $category))
            ->get(['apartment_id', 'amount', 'paid_at'])
            ->groupBy(fn (Payment $p) => $p->apartment_id.'-'.$p->paid_at->month)
            ->map(fn ($ps) => round((float) $ps->sum('amount'), 2));

        $row = 4;
        foreach ($apartments as $apt) {
            // Inquilino de referência: o último do ano (sem bloqueios do Airbnb).
            $b = $apt->bookings()
                ->where('tenant_name', '!=', Booking::BLOCK_NAME)
                ->whereDate('check_in', '<=', $end)
                ->where(fn ($q) => $q->whereNull('check_out')->orWhereDate('check_out', '>=', $start))
                ->orderByDesc('check_in')
                ->first();

            $s->setCellValue("A{$row}", $apt->property ?? 'Kitnets');
            $s->setCellValueExplicit("B{$row}", (string) ($apt->code ?? ''), DataType::TYPE_STRING);
            $s->setCellValue("C{$row}", $b?->tenant_name ?? ($apt->airbnb_ical_url ? 'Airbnb / diárias' : null));
            $s->setCellValue("D{$row}", $this->date($b?->check_in));
            $s->setCellValue("E{$row}", $b && $b->rental_type === 'mensal' && $b->price_per_period !== null
                ? (float) $b->price_per_period
                : ($apt->reference_rent !== null ? (float) $apt->reference_rent : null));
            for ($m = 1; $m <= 12; $m++) {
                $col = Coordinate::stringFromColumnIndex(5 + $m);
                $v = $sums->get($apt->id.'-'.$m);
                if ($v) {
                    $s->setCellValue("{$col}{$row}", $v);
                }
            }
            $s->setCellValue("R{$row}", "=SUM(F{$row}:Q{$row})");
            $row++;
        }
        $last = $row - 1;
        $s->setCellValue("A{$row}", 'Total');
        foreach (range(6, 18) as $c) {
            $col = Coordinate::stringFromColumnIndex($c);
            $s->setCellValue("{$col}{$row}", "=SUM({$col}4:{$col}{$last})");
        }
        $this->totalRow($s, "A{$row}:R{$row}");
        $this->formats($s, 4, $row, dates: ['D'], money: ['E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N', 'O', 'P', 'Q', 'R']);
        $s->getStyle("R4:R{$row}")->getFont()->setBold(true);
        $this->finish($s, "A3:R{$last}");
        $s->freezePane('D4');
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function title(Worksheet $s, string $text, int $cols): void
    {
        $s->setCellValue('A1', $text);
        $s->mergeCells('A1:'.Coordinate::stringFromColumnIndex($cols).'1');
        $s->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $s->getRowDimension(1)->setRowHeight(24);
    }

    /** @param  string[]  $labels */
    private function header(Worksheet $s, int $row, array $labels): void
    {
        $s->fromArray($labels, null, "A{$row}");
        $range = 'A'.$row.':'.Coordinate::stringFromColumnIndex(count($labels)).$row;
        $style = $s->getStyle($range);
        $style->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB(self::HEADER_BG);
        $s->getRowDimension($row)->setRowHeight(20);
    }

    private function totalRow(Worksheet $s, string $range): void
    {
        $style = $s->getStyle($range);
        $style->getFont()->setBold(true);
        $style->getBorders()->getTop()->setBorderStyle(Border::BORDER_MEDIUM);
    }

    /**
     * @param  string[]  $dates
     * @param  string[]  $money
     * @param  string[]  $percent
     */
    private function formats(Worksheet $s, int $first, int $last, array $dates = [], array $money = [], array $percent = []): void
    {
        foreach ($dates as $c) {
            $s->getStyle("{$c}{$first}:{$c}{$last}")->getNumberFormat()->setFormatCode(self::DATE);
        }
        foreach ($money as $c) {
            $s->getStyle("{$c}{$first}:{$c}{$last}")->getNumberFormat()->setFormatCode(self::MONEY);
        }
        foreach ($percent as $c) {
            $s->getStyle("{$c}{$first}:{$c}{$last}")->getNumberFormat()->setFormatCode(self::PERCENT);
        }
    }

    private function finish(Worksheet $s, string $tableRange): void
    {
        $s->setAutoFilter($tableRange);
        $s->freezePane('A4');
        $highest = Coordinate::columnIndexFromString($s->getHighestColumn());
        for ($i = 1; $i <= $highest; $i++) {
            $s->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
        }
        $s->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);
    }

    private function date(mixed $value): ?float
    {
        if ($value === null) {
            return null;
        }
        $c = $value instanceof Carbon ? $value : Carbon::parse($value);

        return ExcelDate::PHPToExcel($c->copy()->startOfDay()->toDateTime());
    }

    private function monthName(Carbon $m): string
    {
        return $m->copy()->locale('pt_BR')->isoFormat('MMMM [de] YYYY');
    }
}
