<?php

namespace App\Services\Rentals;

use App\Models\Apartment;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Lê a planilha de aluguéis da Vó (uma aba por ano: nome, Nº KIT, início,
 * valor contratado, recebido de janeiro a dezembro) e transforma em imóveis,
 * locações e recebimentos.
 *
 * Regras combinadas com a família:
 *  - cada mês com valor é um recebimento daquele imóvel; o que passa do
 *    contratado é "extras" (limpeza, água…), exceto quando o valor é 2 ou 3
 *    vezes o contratado (meses pagos juntos);
 *  - a ocupação vai do início do contrato até o último mês pago; quem pagou
 *    em outubro/novembro do ano corrente segue ocupado (nov/dez ainda não
 *    lançados);
 *  - linhas abaixo do total são inquilinos anteriores: os meses iguais aos
 *    da linha de cima ficam com eles, sem duplicar o valor;
 *  - Airbnb e diárias entram só como recebimento do mês (as estadias vêm do
 *    calendário do Airbnb);
 *  - "302" e "303" não existem: kits que não estão na planilha e não têm
 *    nada lançado são removidos.
 *
 * Reimportar apaga o que a importação anterior criou (marcados com
 * source=planilha / [planilha]) e grava de novo.
 */
class SpreadsheetImporter
{
    public const MARK = '[planilha]';

    /** @var array<string, array{property: string, code: string}> */
    private array $unitCache = [];

    public function __construct(private OccupancyService $occupancy) {}

    /**
     * @param  int[]  $years
     * @return array<string, mixed> plano com linhas, recebimentos e locações
     */
    public function plan(string $path, array $years, ?Carbon $today = null): array
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $book = IOFactory::load($path);

        $rows = [];
        $sheetTotals = [];
        foreach ($years as $year) {
            $sheet = $book->getSheetByName((string) $year);
            if (! $sheet) {
                throw new \RuntimeException("A planilha não tem a aba {$year}.");
            }
            [$parsed, $totals] = $this->parseSheet($sheet, (int) $year);
            $rows = array_merge($rows, $parsed);
            $sheetTotals[$year] = $totals;
        }

        $this->attributeHistory($rows);
        $corrections = $this->fixTypos($rows);

        $payments = [];
        foreach ($rows as $r) {
            foreach ($r['months'] as $m => $v) {
                $payments = array_merge($payments, $this->splitPayment($r, $m, $v));
            }
        }

        $bookings = $this->planBookings($rows, $years, $today);

        return [
            'rows' => $rows,
            'payments' => $payments,
            'bookings' => $bookings,
            'sheet_totals' => $sheetTotals,
            'corrections' => $corrections,
            'units' => collect($rows)->map(fn ($r) => $r['property'].'|'.$r['code'])->unique()->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, int> contagens do que foi feito
     */
    public function apply(User $user, array $plan): array
    {
        return DB::transaction(function () use ($user, $plan) {
            // Desfaz importação anterior.
            $aptIds = $user->apartments()->pluck('id');
            $deletedPayments = Payment::whereIn('apartment_id', $aptIds)->where('source', 'planilha')->delete();
            $deletedBookings = Booking::whereIn('apartment_id', $aptIds)->where('notes', 'like', '%'.self::MARK.'%')->delete();

            // Imóveis.
            $apts = [];
            $created = 0;
            foreach ($plan['units'] as $key) {
                [$property, $code] = explode('|', $key, 2);
                $apt = $user->apartments()->where('property', $property)->where('code', $code)->first();
                if (! $apt) {
                    $apt = $user->apartments()->create([
                        'property' => $property,
                        'code' => $code,
                        'name' => $property === Apartment::KITNETS ? 'kitnet' : trim("{$property} {$code}"),
                    ]);
                    $created++;
                }
                $apts[$key] = $apt;
            }

            // Kits que não estão na planilha e nunca tiveram nada lançado (302, 303).
            $removed = $user->apartments()
                ->where('property', Apartment::KITNETS)
                ->whereNotIn('id', collect($apts)->pluck('id'))
                ->whereNull('airbnb_ical_url')
                ->doesntHave('bookings')
                ->doesntHave('payments')
                ->get();
            $removedCodes = $removed->pluck('code')->all();
            $removed->each->delete();

            // Locações.
            $bookingIds = [];
            foreach ($plan['bookings'] as $i => $b) {
                $booking = $apts[$b['unit']]->bookings()->create([
                    'tenant_name' => $b['tenant_name'],
                    'check_in' => $b['check_in'],
                    'check_out' => $b['check_out'],
                    'rental_type' => 'mensal',
                    'platform' => 'direto',
                    'price_per_period' => $b['price'],
                    'notes' => self::MARK.' '.$b['source'],
                ]);
                $bookingIds[$i] = $booking;
            }

            // Valor de referência = contratado da locação mais recente.
            foreach (collect($plan['bookings'])->groupBy('unit') as $unit => $list) {
                $latest = $list->sortByDesc('check_in')->first();
                if ($latest['price'] !== null) {
                    $apts[$unit]->update(['reference_rent' => $latest['price']]);
                }
            }

            // Recebimentos, ligados à locação do mês quando houver.
            foreach ($plan['payments'] as $p) {
                $apt = $apts[$p['unit']];
                $ref = Carbon::parse($p['month']);
                $booking = collect($bookingIds)->first(fn (Booking $b) => $b->apartment_id === $apt->id
                    && $b->check_in->lte($ref->copy()->endOfMonth())
                    && ($b->check_out === null || $b->check_out->gte($ref)));

                Payment::create([
                    'apartment_id' => $apt->id,
                    'booking_id' => $booking?->id,
                    'amount' => $p['amount'],
                    'category' => $p['category'],
                    'paid_at' => $ref->toDateString(),
                    'reference_month' => $ref->toDateString(),
                    'period_label' => ucfirst($ref->copy()->locale('pt_BR')->isoFormat('MMMM/YYYY')),
                    'source' => 'planilha',
                    'notes' => $p['note'],
                ]);
            }

            return [
                'imoveis_criados' => $created,
                'kits_removidos' => count($removedCodes),
                'kits_removidos_codigos' => implode(', ', $removedCodes),
                'locacoes' => count($plan['bookings']),
                'recebimentos' => count($plan['payments']),
                'apagados_importacao_anterior' => $deletedBookings + $deletedPayments,
            ];
        });
    }

    // ── leitura ─────────────────────────────────────────────────────────

    /**
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, float>}
     */
    private function parseSheet(Worksheet $sheet, int $year): array
    {
        [$headerRow, $kitCol] = $this->findHeader($sheet);
        $nameCol = $kitCol - 1;
        $startCol = $kitCol + 1;
        $contractCol = $kitCol + 2;
        $firstMonthCol = $kitCol + 3;

        $rows = [];
        $totals = [];
        $afterTotal = false;
        $maxRow = $sheet->getHighestDataRow();

        for ($r = $headerRow + 1; $r <= $maxRow; $r++) {
            $name = $this->text($sheet, $nameCol, $r);
            $kitRaw = $this->raw($sheet, $kitCol, $r);

            $monthCells = [];
            $isTotalRow = false;
            for ($m = 1; $m <= 12; $m++) {
                $cell = $sheet->getCell(Coordinate::stringFromColumnIndex($firstMonthCol + $m - 1).$r);
                $rawV = $cell->getValue();
                if (is_string($rawV) && str_starts_with(strtoupper($rawV), '=SUM')) {
                    $isTotalRow = true;
                }
                $v = $cell->getCalculatedValue();
                if (is_numeric($v) && (float) $v > 0) {
                    $monthCells[$m] = round((float) $v, 2);
                }
            }

            if ($isTotalRow && $name === '') {
                $afterTotal = true;
                $totals = $monthCells;

                continue;
            }
            if ($name === '' || $kitRaw === null || $kitRaw === '') {
                continue;
            }

            [$property, $code] = $this->classify($name, (string) $kitRaw);
            $upper = mb_strtoupper($name);
            $contract = $this->number($sheet, $contractCol, $r);
            $isAirbnb = str_contains($upper, 'ARBY') || str_contains($upper, 'AIRBNB');
            $isDaily = $isAirbnb || preg_match('/^DI[AÁ]RI/u', $upper)
                || ((str_contains($upper, 'DIARI') || str_contains($upper, 'DIÁRI')) && ! $contract);

            $rows[] = [
                'year' => $year,
                'sheet_row' => $r,
                'history' => $afterTotal,
                'name' => preg_replace('/\s+/', ' ', trim($name)),
                'property' => $property,
                'code' => $code,
                'unit' => $property.'|'.$code,
                'start' => $this->date($sheet, $startCol, $r),
                'contract' => $contract,
                'kind' => $isAirbnb ? 'airbnb' : ($isDaily ? 'diarias' : 'mensal'),
                'months' => $monthCells,
            ];
        }

        return [$rows, $totals];
    }

    /** @return array{0: int, 1: int} linha do cabeçalho e coluna do "Nº KIT" */
    private function findHeader(Worksheet $sheet): array
    {
        $maxCol = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
        for ($r = 1; $r <= 10; $r++) {
            for ($c = 1; $c <= $maxCol; $c++) {
                $v = mb_strtoupper(trim((string) $sheet->getCell(Coordinate::stringFromColumnIndex($c).$r)->getValue()));
                if (preg_match('/^N[º°O]?\.?\s*KIT$/u', $v)) {
                    return [$r, $c];
                }
            }
        }
        throw new \RuntimeException("Não achei o cabeçalho \"Nº KIT\" na aba {$sheet->getTitle()}.");
    }

    /**
     * Qual imóvel é a linha. O prédio das kitnets é o padrão; os outros vêm
     * do texto do nome ("Andradas 853", "Edif Fernanda"…) ou do número.
     *
     * @return array{0: string, 1: string}
     */
    public function classify(string $name, string $kit): array
    {
        $n = mb_strtoupper($this->ascii($name));
        $kit = strtoupper(trim(preg_replace('/\.0+$/', '', $kit)));

        if (str_contains($n, 'ANDRADAS')) {
            return ['Andradas 853', $kit === '2' ? '2º piso' : $kit];
        }
        if (preg_match('/^\d+A$/', $kit) || preg_match('/ED(I)?F\.?\s+FERNANDA/', $n)) {
            return ['Edif. Fernanda', $kit];
        }
        if (str_contains($n, 'TAMANDAR')) {
            return ['Tamandaré', $kit];
        }
        if (str_contains($n, 'GETULIO')) {
            if (str_contains($n, '2600')) {
                return ['Getúlio 2600', 'Sala frente'];
            }

            return ['Getúlio 715', 'Sala'];
        }
        if (preg_match('/^[1-3]0[1-6]$/', $kit)) {
            return [Apartment::KITNETS, $kit];
        }
        if (str_contains($n, 'NOVA ERA')) {
            return ['Nova Era', $kit];
        }

        return ['Outros', $kit];
    }

    // ── regras ──────────────────────────────────────────────────────────

    /**
     * Linhas abaixo do total (inquilinos anteriores) ficam com os meses em que
     * o valor é igual ao da linha atual do mesmo imóvel; a linha atual perde
     * esses meses para não contar duas vezes. Linhas de histórico idênticas
     * (mesmo imóvel, meses e valores) viram uma só, com os dois nomes.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function attributeHistory(array &$rows): void
    {
        foreach ($rows as $i => &$h) {
            if (! $h['history']) {
                continue;
            }
            // Duplicata de outra linha de histórico.
            foreach ($rows as $j => $other) {
                if ($j >= $i || ! $other['history'] || $other['year'] !== $h['year'] || $other['unit'] !== $h['unit']) {
                    continue;
                }
                $common = array_intersect_assoc($h['months'], $other['months']);
                if ($common && count($common) === count($h['months'])) {
                    $rows[$j]['name'] .= ' / '.$h['name'];
                    $h['months'] = [];
                    $h['duplicate_of'] = $other['sheet_row'];
                }
            }
            if (! $h['months']) {
                continue;
            }
            foreach ($rows as $j => &$main) {
                if ($main['history'] || $main['year'] !== $h['year'] || $main['unit'] !== $h['unit']) {
                    continue;
                }
                foreach ($h['months'] as $m => $v) {
                    if (isset($main['months'][$m]) && abs($main['months'][$m] - $v) < 0.01) {
                        unset($main['months'][$m]);
                    }
                }
            }
            unset($main);
        }
        unset($h);
    }

    /**
     * Valor 10x maior que todos os outros meses da linha (um dígito a mais):
     * corrige e devolve a lista do que foi corrigido.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, string>
     */
    private function fixTypos(array &$rows): array
    {
        $out = [];
        foreach ($rows as &$r) {
            if ($r['kind'] !== 'mensal' || count($r['months']) < 4) {
                continue;
            }
            foreach ($r['months'] as $m => $v) {
                $others = array_values(array_diff_key($r['months'], [$m => true]));
                sort($others);
                $median = $others[intdiv(count($others), 2)];
                $tenth = $v / 10;
                if ($median > 0 && $v > 6 * $median && abs($tenth - $median) / $median < 0.15) {
                    $fixed = round($tenth, 2);
                    // Mantém os centavos: 7.922,38 → 792,38 (tira um dígito da parte inteira).
                    $intPart = (string) (int) floor($v);
                    $cents = round($v - floor($v), 2);
                    // Referência para escolher o dígito: o mês vizinho (anterior, senão o seguinte).
                    $keys = array_keys($r['months']);
                    $pos = array_search($m, $keys, true);
                    $ref = $r['months'][$keys[$pos - 1] ?? $keys[$pos + 1]] ?? $median;
                    $median = $ref;
                    $best = abs($fixed - $median);
                    foreach (range(0, strlen($intPart) - 1) as $i) {
                        $candidate = round((float) (substr($intPart, 0, $i).substr($intPart, $i + 1)) + $cents, 2);
                        if (abs($candidate - $median) < $best) {
                            [$fixed, $best] = [$candidate, abs($candidate - $median)];
                        }
                    }
                    $r['months'][$m] = $fixed;
                    $r['fixed'][$m] = $v;
                    $out[] = sprintf('%s %s, %02d/%d: %s → %s', $r['property'], $r['code'], $m, $r['year'],
                        number_format($v, 2, ',', '.'), number_format($fixed, 2, ',', '.'));
                }
            }
        }
        unset($r);

        return $out;
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array<int, array<string, mixed>>
     */
    private function splitPayment(array $r, int $month, float $value): array
    {
        $ym = sprintf('%04d-%02d-01', $r['year'], $month);
        $base = ['unit' => $r['unit'], 'month' => $ym, 'year' => $r['year'], 'row' => $r['sheet_row']];
        $c = $r['contract'];

        if (isset($r['fixed'][$month])) {
            return [$base + ['amount' => $value, 'category' => Payment::ALUGUEL,
                'note' => 'Corrigido de '.number_format($r['fixed'][$month], 2, ',', '.').' (digitação)']];
        }
        $monthEnd = Carbon::create($r['year'], $month, 1)->endOfMonth();
        if ($r['start'] && $monthEnd->lt(Carbon::parse($r['start']))) {
            // Mês antes do contrato atual: era outro inquilino ou diárias.
            return [$base + ['amount' => $value, 'category' => Payment::ALUGUEL, 'note' => 'Antes do contrato atual (planilha)']];
        }

        if ($r['kind'] !== 'mensal' || ! $c) {
            $note = $r['kind'] === 'airbnb' ? 'Airbnb (planilha)' : ($r['kind'] === 'diarias' ? 'Diárias (planilha)' : 'Planilha');

            return [$base + ['amount' => $value, 'category' => Payment::ALUGUEL, 'note' => $note]];
        }

        $ratio = $value / $c;
        if ($ratio >= 1.9 && abs($ratio - round($ratio)) < 0.05) {
            return [$base + ['amount' => $value, 'category' => Payment::ALUGUEL, 'note' => round($ratio).' meses juntos (planilha)']];
        }
        if ($value > $c + 0.01) {
            return [
                $base + ['amount' => round($c, 2), 'category' => Payment::ALUGUEL, 'note' => 'Planilha'],
                $base + ['amount' => round($value - $c, 2), 'category' => Payment::EXTRAS, 'note' => 'Acima do contratado (planilha)'],
            ];
        }

        return [$base + ['amount' => $value, 'category' => Payment::ALUGUEL, 'note' => 'Planilha']];
    }

    /**
     * Locações mensais a partir dos meses pagos. Ordem de prioridade: linhas
     * atuais do ano mais novo, depois histórico, depois anos anteriores; cada
     * nova locação é cortada para não sobrepor as que já existem no imóvel.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  int[]  $years
     * @return array<int, array<string, mixed>>
     */
    private function planBookings(array $rows, array $years, Carbon $today): array
    {
        $current = max($years);
        $ordered = collect($rows)
            ->filter(fn ($r) => $r['kind'] === 'mensal')
            ->sortBy(fn ($r) => [-$r['year'], $r['history'] ? 1 : 0, $r['sheet_row']])
            ->values();

        // Meses com algum recebimento por imóvel, para saber se houve vazio.
        $paid = [];
        foreach ($rows as $r) {
            foreach (array_keys($r['months']) as $m) {
                $paid[$r['unit']][sprintf('%04d-%02d', $r['year'], $m)] = true;
            }
        }
        $latestPaid = collect($paid)->map(fn ($ms) => max(array_keys($ms)));

        $byUnit = [];
        $out = [];
        foreach ($ordered as $r) {
            $months = array_keys($r['months']);
            $start = $r['start'] ? Carbon::parse($r['start']) : null;

            // Data de início de outro ano (linha copiada) com 2+ meses sem nenhum
            // recebimento no imóvel antes do 1º pagamento: começa no 1º pagamento.
            if ($start && $months && $start->year < $r['year'] && in_array($start->year, $years, true)) {
                $firstPaid = Carbon::create($r['year'], min($months), 1);
                $gap = 0;
                $anyPaid = false;
                for ($d = $start->copy()->startOfMonth(); $d->lt($firstPaid); $d->addMonth()) {
                    $gap++;
                    $anyPaid = $anyPaid || isset($paid[$r['unit']][$d->format('Y-m')]);
                }
                if ($gap >= 2 && ! $anyPaid) {
                    $start = $firstPaid;
                }
            }

            if (! $months) {
                // Contrato novo ainda sem recebimento (ex.: começou em novembro).
                if ($start && $r['year'] === $current && ! $r['history'] && $start->gte($today->copy()->subMonths(3))) {
                    $this->addBooking($out, $byUnit, $r, $start, null);
                }

                continue;
            }

            $first = Carbon::create($r['year'], min($months), 1);
            $last = Carbon::create($r['year'], max($months), 1);
            // Pagou em outubro/novembro do ano atual (nov/dez ainda não lançados) e
            // ninguém pagou depois no mesmo imóvel: continua lá.
            $stillThere = $r['year'] === $current && $last->month >= 10
                && $latestPaid->get($r['unit']) === $last->format('Y-m');
            $end = $stillThere ? null : $last->copy()->endOfMonth()->startOfDay();

            if ($start && $start->gt($last->copy()->endOfMonth())) {
                // Início depois dos pagamentos: os meses são do inquilino anterior.
                $this->addBooking($out, $byUnit, ['name' => 'Inquilino anterior'] + $r, $first, $end, 'antes de '.$start->format('d/m/Y'));

                continue;
            }
            if ($start && $start->gt($first->copy()->endOfMonth())) {
                $this->addBooking($out, $byUnit, ['name' => 'Inquilino anterior'] + $r, $first, $start->copy()->subDay());
                $this->addBooking($out, $byUnit, $r, $start, $end);

                continue;
            }

            $this->addBooking($out, $byUnit, $r, $start && $start->lt($first) ? $start : $first, $end);
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $out
     * @param  array<string, array<int, array{0: Carbon, 1: ?Carbon}>>  $byUnit
     * @param  array<string, mixed>  $r
     */
    private function addBooking(array &$out, array &$byUnit, array $r, Carbon $in, ?Carbon $end, string $extra = ''): void
    {
        $in = $in->copy()->startOfDay();
        foreach ($byUnit[$r['unit']] ?? [] as [$oIn, $oOut]) {
            $overlaps = $in->lte($oOut ?? Carbon::create(9999)) && ($end === null || $end->gte($oIn));
            if (! $overlaps) {
                continue;
            }
            if ($in->lt($oIn)) {
                // Corta o fim para o dia anterior à locação que já existe.
                $end = $oIn->copy()->subDay();
            } elseif ($oOut !== null && ($end === null || $end->gt($oOut))) {
                $in = $oOut->copy()->addDay();
            } else {
                return; // totalmente coberta
            }
        }
        if ($end !== null && $end->lt($in)) {
            return;
        }

        $byUnit[$r['unit']][] = [$in, $end];
        $out[] = [
            'unit' => $r['unit'],
            'tenant_name' => $r['name'],
            'check_in' => $in->toDateString(),
            'check_out' => $end?->toDateString(),
            'price' => $r['contract'],
            'source' => "aba {$r['year']}, linha {$r['sheet_row']}".($extra ? " ({$extra})" : ''),
        ];
    }

    // ── células ─────────────────────────────────────────────────────────

    private function raw(Worksheet $s, int $col, int $row): mixed
    {
        $v = $s->getCell(Coordinate::stringFromColumnIndex($col).$row)->getCalculatedValue();

        return is_float($v) && floor($v) === $v ? (string) (int) $v : $v;
    }

    private function text(Worksheet $s, int $col, int $row): string
    {
        $v = $s->getCell(Coordinate::stringFromColumnIndex($col).$row)->getValue();

        return is_string($v) && ! str_starts_with($v, '=') ? trim($v) : '';
    }

    private function number(Worksheet $s, int $col, int $row): ?float
    {
        $v = $s->getCell(Coordinate::stringFromColumnIndex($col).$row)->getCalculatedValue();

        return is_numeric($v) && (float) $v > 0 ? round((float) $v, 2) : null;
    }

    private function date(Worksheet $s, int $col, int $row): ?string
    {
        $v = $s->getCell(Coordinate::stringFromColumnIndex($col).$row)->getValue();
        if (is_numeric($v) && $v > 20000 && $v < 80000) {
            return Carbon::instance(ExcelDate::excelToDateTimeObject($v))->toDateString();
        }
        if ($v instanceof \DateTimeInterface) {
            return Carbon::instance($v)->toDateString();
        }

        return null;
    }

    private function ascii(string $s): string
    {
        return strtr($s, ['Á' => 'A', 'á' => 'a', 'É' => 'E', 'é' => 'e', 'Í' => 'I', 'í' => 'i', 'Ó' => 'O', 'ó' => 'o', 'Ú' => 'U', 'ú' => 'u', 'Â' => 'A', 'â' => 'a', 'Ê' => 'E', 'ê' => 'e', 'Ô' => 'O', 'ô' => 'o', 'Ã' => 'A', 'ã' => 'a', 'Õ' => 'O', 'õ' => 'o', 'Ç' => 'C', 'ç' => 'c']);
    }
}
