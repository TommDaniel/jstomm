<?php

namespace Tests\Feature;

use App\Models\Apartment;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class KitnetsPanelTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function kit(string $code, array $attrs = []): Apartment
    {
        return Apartment::factory()->create(['user_id' => $this->user->id, 'name' => 'kitnet', 'code' => $code] + $attrs);
    }

    private function booking(Apartment $apt, string $in, ?string $out, array $attrs = []): Booking
    {
        return Booking::factory()->create(array_merge([
            'apartment_id' => $apt->id,
            'check_in' => $in,
            'check_out' => $out,
            'rental_type' => 'mensal',
            'platform' => 'direto',
            'price_per_period' => 900,
        ], $attrs));
    }

    public function test_today_reports_status_sorted_by_kit_number(): void
    {
        $k202 = $this->kit('202');
        $k101 = $this->kit('101');
        $k103 = $this->kit('103');
        $this->booking($k202, '2026-12-01', '2027-01-20', ['tenant_name' => 'Ana']);
        $this->booking($k101, '2026-11-01', '2026-12-10');
        $this->booking($k103, '2026-12-14', '2026-12-16', ['tenant_name' => Booking::BLOCK_NAME, 'price_per_period' => null]);

        $res = $this->getJson('/api/kitnets/hoje')->assertOk();

        $this->assertSame(['101', '103', '202'], array_column($res->json('kits'), 'code'));
        $this->assertSame(['ocupado' => 1, 'vago' => 1, 'bloqueado' => 1, 'total' => 3], $res->json('counts'));
        $this->assertSame('vago', $res->json('kits.0.status'));
        $this->assertSame('2026-12-11', $res->json('kits.0.vacant_since'));
        $this->assertSame('bloqueado', $res->json('kits.1.status'));
        $this->assertSame('Ana', $res->json('kits.2.booking.tenant_name'));
        $this->assertSame('2027-01-20', $res->json('kits.2.until'));
        $this->assertSame(2, $res->json('kits.2.floor'));
    }

    public function test_checkout_day_is_still_occupied(): void
    {
        $k = $this->kit('201');
        $this->booking($k, '2026-12-01', '2026-12-15');

        $this->getJson('/api/kitnets/hoje')->assertJsonPath('kits.0.status', 'ocupado');
    }

    public function test_finance_prorates_monthly_rent_and_sums_payments(): void
    {
        $k = $this->kit('202');
        // 16 de 31 dias em dezembro.
        $b = $this->booking($k, '2026-12-16', null, ['price_per_period' => 3100]);
        Payment::factory()->create(['booking_id' => $b->id, 'amount' => 1000, 'paid_at' => '2026-12-16']);
        Payment::factory()->create(['booking_id' => $b->id, 'amount' => 500, 'paid_at' => '2026-11-30']);
        $this->kit('203');

        $res = $this->getJson('/api/kitnets/numeros?month=2026-12')->assertOk();

        $this->assertEquals(1600.0, $res->json('totals.expected'));
        $this->assertEquals(1000.0, $res->json('totals.received'));
        $this->assertEquals(-600.0, $res->json('totals.balance'));
        $this->assertSame(16, $res->json('apartments.0.occupied_days'));
        $this->assertEqualsWithDelta(16 / 62, $res->json('totals.occupancy_rate'), 0.0001);
        $this->assertCount(12, $res->json('series'));
        $this->assertSame('2026-12', $res->json('series.11.month'));
    }

    public function test_finance_counts_airbnb_nights_without_value(): void
    {
        $k = $this->kit('104');
        $this->booking($k, '2026-12-03', '2026-12-05', ['rental_type' => 'diaria', 'platform' => 'airbnb', 'price_per_period' => null]);

        $res = $this->getJson('/api/kitnets/numeros?month=2026-12')->assertOk();

        $this->assertSame(3, $res->json('apartments.0.occupied_days'));
        $this->assertSame(1, $res->json('totals.bookings_without_value'));
        $this->assertEquals(0, $res->json('totals.expected'));
    }

    public function test_spreadsheet_download_has_expected_sheets(): void
    {
        $k = $this->kit('202');
        $b = $this->booking($k, '2026-12-01', '2027-01-20', ['tenant_name' => 'Ana']);
        Payment::factory()->create(['booking_id' => $b->id, 'amount' => 900, 'paid_at' => '2026-12-05']);

        $res = $this->get('/api/kitnets/planilha?month=2026-12')->assertOk();
        $this->assertStringContainsString('relacao-2026-12.xlsx', $res->headers->get('content-disposition'));

        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $res->streamedContent());
        $book = IOFactory::load($path);
        @unlink($path);

        $this->assertSame(
            ['Relação do mês', 'Situação hoje', 'Mês por imóvel', 'Resumo 12 meses', 'Locações', 'Recebimentos'],
            $book->getSheetNames()
        );
        $rel = $book->getSheetByName('Relação do mês');
        $this->assertSame('Ana', $rel->getCell('C4')->getValue());
        $this->assertSame(900.0, (float) $rel->getCell('H4')->getValue());

        // Planilha do ano no formato da Vó: total da linha soma só os meses.
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $this->get('/api/kitnets/planilha-ano?year=2026')->assertOk()->streamedContent());
        $year = IOFactory::load($path);
        @unlink($path);
        $this->assertSame(['Aluguéis 2026', 'Extras 2026'], $year->getSheetNames());
        $grid = $year->getSheetByName('Aluguéis 2026');
        $this->assertSame('202', $grid->getCell('B4')->getValue());
        $this->assertSame('Ana', $grid->getCell('C4')->getValue());
        $this->assertSame(900.0, (float) $grid->getCell('Q4')->getValue());
        $this->assertSame('=SUM(F4:Q4)', $grid->getCell('R4')->getValue());
        $today = $book->getSheetByName('Situação hoje');
        $this->assertSame('Kit 202', $today->getCell('A4')->getValue());
        $this->assertSame('Ocupado', $today->getCell('B4')->getValue());
        $this->assertSame(900.0, (float) $book->getSheetByName('Recebimentos')->getCell('F4')->getValue());
        $this->assertSame('=SUM(F4:F4)', $book->getSheetByName('Recebimentos')->getCell('F5')->getValue());
    }

    public function test_rent_vacate_and_receive(): void
    {
        $k = $this->kit('202');

        $this->postJson("/api/kitnets/{$k->id}/alugar", [
            'check_in' => '2026-12-15', 'check_out' => '2027-01-20', 'value' => 950, 'tenant_name' => 'Ana',
        ])->assertCreated()->assertJsonPath('rental_type', 'mensal');

        $this->postJson("/api/kitnets/{$k->id}/alugar", ['check_in' => '2026-12-20', 'check_out' => '2026-12-30'])
            ->assertStatus(422);

        $this->postJson("/api/kitnets/{$k->id}/receber", ['amount' => 950, 'extras' => 80])->assertCreated()
            ->assertJsonPath('0.period_label', 'Dezembro/2026')
            ->assertJsonPath('0.category', 'aluguel')
            ->assertJsonPath('1.category', 'extras')
            ->assertJsonPath('1.amount', '80.00');
        $this->postJson("/api/kitnets/{$k->id}/receber", [])->assertStatus(422);

        Carbon::setTestNow('2026-12-20 09:00:00');
        $this->postJson("/api/kitnets/{$k->id}/vagar")->assertOk()->assertJsonPath('check_out', '2026-12-19T00:00:00.000000Z');
        $this->postJson("/api/kitnets/{$k->id}/vagar")->assertStatus(422);
        $this->getJson('/api/kitnets/hoje')->assertJsonPath('kits.0.status', 'vago');
    }

    public function test_rent_with_total_value_stores_daily_rate(): void
    {
        $k = $this->kit('105');

        $this->postJson("/api/kitnets/{$k->id}/alugar", [
            'check_in' => '2026-12-15', 'check_out' => '2026-12-19', 'value' => 500, 'value_kind' => 'total',
        ])->assertCreated()->assertJsonPath('rental_type', 'diaria')->assertJsonPath('price_per_period', '100.00');
    }

    public function test_cannot_touch_other_users_kit(): void
    {
        $other = Apartment::factory()->create(['code' => '999']);

        $this->postJson("/api/kitnets/{$other->id}/alugar", ['check_in' => '2026-12-15'])->assertForbidden();
        $this->postJson("/api/kitnets/{$other->id}/vagar")->assertForbidden();
    }

    public function test_kit_number_is_unique_per_owner(): void
    {
        $this->kit('202');

        $this->postJson('/api/apartments', ['name' => 'kitnet', 'code' => '202'])->assertStatus(422);
        $this->postJson('/api/apartments', ['name' => 'kitnet', 'code' => '207', 'reference_rent' => 900])
            ->assertCreated()->assertJsonPath('code', '207');
    }

    public function test_move_airbnb_booking_to_free_kit(): void
    {
        $k101 = $this->kit('101');
        $k106 = $this->kit('106');
        $k105 = $this->kit('105');
        $b = $this->booking($k101, '2026-12-15', '2026-12-18', ['platform' => 'airbnb', 'rental_type' => 'diaria', 'price_per_period' => null, 'external_uid' => 'u1']);
        $this->booking($k105, '2026-12-17', '2026-12-30');

        $free = $this->getJson("/api/kitnets/reservas/{$b->id}/kits-livres")->assertOk()->json();
        $this->assertSame(['106'], array_column($free, 'code'));

        $this->postJson("/api/kitnets/reservas/{$b->id}/trocar-kit", ['apartment_id' => $k105->id])->assertStatus(422);
        $this->postJson("/api/kitnets/reservas/{$b->id}/trocar-kit", ['apartment_id' => $k106->id])
            ->assertOk()->assertJsonPath('apartment_id', $k106->id)->assertJsonPath('listing_apartment_id', $k101->id);

        $res = $this->getJson('/api/kitnets/hoje');
        $this->assertSame('vago', $res->json('kits.0.status'));
        $this->assertSame('ocupado', $res->json('kits.2.status'));
        $this->assertSame('Kit 101', $res->json('kits.2.booking.listing'));
    }

    public function test_cannot_move_to_other_users_kit(): void
    {
        $k = $this->kit('101');
        $b = $this->booking($k, '2026-12-15', '2026-12-18');
        $other = Apartment::factory()->create(['code' => '106']);

        $this->postJson("/api/kitnets/reservas/{$b->id}/trocar-kit", ['apartment_id' => $other->id])->assertForbidden();
    }
}
