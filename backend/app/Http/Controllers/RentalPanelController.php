<?php

namespace App\Http\Controllers;

use App\Models\Apartment;
use App\Models\Booking;
use App\Services\Rentals\FinanceService;
use App\Services\Rentals\MonthlyReport;
use App\Services\Rentals\MonthlyReportPdf;
use App\Services\Rentals\OccupancyService;
use App\Services\Rentals\QuickRentalService;
use App\Services\Rentals\SpreadsheetExporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Endpoints da tela simples da Vó: situação de hoje, números do mês,
 * planilha e as três ações rápidas (alugar, vagar, receber).
 */
class RentalPanelController extends Controller
{
    public function __construct(
        private OccupancyService $occupancy,
        private FinanceService $finance,
        private QuickRentalService $quick,
    ) {}

    public function today(Request $request): JsonResponse
    {
        $kits = $this->occupancy->snapshot($request->user());

        return response()->json([
            'date' => Carbon::today()->toDateString(),
            'counts' => [
                'ocupado' => $kits->where('status', OccupancyService::OCUPADO)->count(),
                'vago' => $kits->where('status', OccupancyService::VAGO)->count(),
                'bloqueado' => $kits->where('status', OccupancyService::BLOQUEADO)->count(),
                'total' => $kits->count(),
            ],
            'kits' => $kits,
        ]);
    }

    public function finance(Request $request): JsonResponse
    {
        $month = $this->monthParam($request);

        return response()->json([
            ...$this->finance->month($request->user(), $month),
            'series' => $this->finance->series($request->user(), $month, 12),
        ]);
    }

    public function export(Request $request, SpreadsheetExporter $exporter): StreamedResponse
    {
        $month = $this->monthParam($request);
        $book = $exporter->build($request->user(), $month);
        $name = 'relacao-'.$month->format('Y-m').'.xlsx';

        return response()->streamDownload(function () use ($exporter, $book) {
            $exporter->save($book, 'php://output');
        }, $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** PDF da relação do mês. */
    public function reportPdf(Request $request, MonthlyReport $report, MonthlyReportPdf $pdf): Response
    {
        $month = $this->monthParam($request);
        $content = $pdf->render($report->build($request->user(), $month));

        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="alugueis-'.$month->format('Y-m').'.pdf"',
        ]);
    }

    /** Planilha do ano no formato da Vó. */
    public function yearSheet(Request $request, SpreadsheetExporter $exporter): StreamedResponse
    {
        $request->validate(['year' => 'nullable|integer|min:2015|max:2100']);
        $year = $request->integer('year') ?: now()->year;
        $book = $exporter->buildYear($request->user(), $year);

        return response()->streamDownload(function () use ($exporter, $book) {
            $exporter->save($book, 'php://output');
        }, "alugueis-{$year}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function rent(Request $request, Apartment $apartment): JsonResponse
    {
        $this->authorize('update', $apartment);

        $v = $request->validate([
            'tenant_name' => 'nullable|string|max:255',
            'check_in' => 'required|date',
            'check_out' => 'nullable|date|after_or_equal:check_in',
            'value' => 'nullable|numeric|min:0',
            'value_kind' => 'nullable|in:mensal,total',
            'notes' => 'nullable|string|max:2000',
        ]);

        $booking = $this->quick->rent(
            $apartment,
            Carbon::parse($v['check_in']),
            isset($v['check_out']) ? Carbon::parse($v['check_out']) : null,
            isset($v['value']) ? (float) $v['value'] : null,
            $v['tenant_name'] ?? null,
            $v['value_kind'] ?? 'mensal',
            $v['notes'] ?? null,
        );

        return response()->json($booking, 201);
    }

    public function vacate(Request $request, Apartment $apartment): JsonResponse
    {
        $this->authorize('update', $apartment);

        $v = $request->validate(['date' => 'nullable|date']);
        $booking = $this->quick->vacate($apartment, isset($v['date']) ? Carbon::parse($v['date']) : null);

        if (! $booking) {
            return response()->json(['message' => "{$apartment->label()} já está vago."], 422);
        }

        return response()->json($booking);
    }

    public function receive(Request $request, Apartment $apartment): JsonResponse
    {
        $this->authorize('update', $apartment);

        $v = $request->validate([
            'amount' => 'nullable|numeric|min:0',
            'extras' => 'nullable|numeric|min:0',
            'paid_at' => 'nullable|date',
            'period_label' => 'nullable|string|max:255',
        ]);

        $payments = $this->quick->registerPayment(
            $apartment,
            (float) ($v['amount'] ?? 0),
            isset($v['paid_at']) ? Carbon::parse($v['paid_at']) : null,
            $v['period_label'] ?? null,
            (float) ($v['extras'] ?? 0),
        );

        return response()->json($payments, 201);
    }

    public function freeKits(Booking $booking): JsonResponse
    {
        $this->authorize('update', $booking);

        return response()->json($this->quick->freeKitsFor($booking)->map(fn (Apartment $a) => [
            'id' => $a->id,
            'code' => $a->code,
            'label' => $a->label(),
        ])->values());
    }

    public function move(Request $request, Booking $booking): JsonResponse
    {
        $this->authorize('update', $booking);
        $v = $request->validate(['apartment_id' => 'required|integer|exists:apartments,id']);
        $target = Apartment::findOrFail($v['apartment_id']);
        $this->authorize('update', $target);

        return response()->json($this->quick->move($booking, $target));
    }

    private function monthParam(Request $request): Carbon
    {
        $request->validate(['month' => ['nullable', 'regex:/^\d{4}-\d{2}$/']]);
        $m = $request->query('month');

        return $m ? Carbon::createFromFormat('!Y-m', $m) : Carbon::today()->startOfMonth();
    }
}
