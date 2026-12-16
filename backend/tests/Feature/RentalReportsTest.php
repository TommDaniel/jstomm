<?php

namespace Tests\Feature;

use App\Mail\DailyRentalDigest;
use App\Mail\RentalReport;
use App\Models\Apartment;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RentalReportsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-14 08:00'); // segunda-feira
        config(['services.rentals.digest_email' => 'vo@example.test']);
        $this->user = User::factory()->create();

        $k202 = $this->apt('202');
        $k105 = $this->apt('105');
        $this->apt('102', 'Andradas 853');
        Booking::factory()->create(['apartment_id' => $k202->id, 'tenant_name' => 'Ana', 'check_in' => '2026-12-14', 'check_out' => '2027-01-20', 'rental_type' => 'mensal', 'price_per_period' => 1500, 'platform' => 'direto']);
        Booking::factory()->create(['apartment_id' => $k105->id, 'tenant_name' => 'Bruno', 'check_in' => '2026-11-01', 'check_out' => '2026-12-17', 'rental_type' => 'mensal', 'price_per_period' => 1400, 'platform' => 'direto']);
        Booking::factory()->create(['apartment_id' => $k105->id, 'tenant_name' => Booking::BLOCK_NAME, 'check_in' => '2026-12-14', 'check_out' => '2026-12-15', 'platform' => 'airbnb']);
        Payment::create(['apartment_id' => $k202->id, 'amount' => 1500, 'category' => 'aluguel', 'paid_at' => '2026-11-10']);
        Payment::create(['apartment_id' => $k202->id, 'amount' => 80, 'category' => 'extras', 'paid_at' => '2026-11-10']);
    }

    private function apt(string $code, string $property = 'Kitnets'): Apartment
    {
        return $this->user->apartments()->create(['code' => $code, 'name' => 'kit', 'property' => $property]);
    }

    public function test_daily_puts_todays_check_in_in_the_subject(): void
    {
        Mail::fake();
        $this->artisan('rentals:digest')->assertSuccessful();

        Mail::assertSent(DailyRentalDigest::class, function (DailyRentalDigest $m) {
            $this->assertStringStartsWith('Hoje entra: Kit 202', $m->envelope()->subject);
            // Bloqueio do calendário não aparece como entrada.
            $this->assertCount(1, $m->data['checkInsToday']);
            $this->assertStringContainsString('Entra</strong> no Kit 202: Ana', $m->render());

            return true;
        });
    }

    public function test_weekly_lists_entries_and_exits_with_pdf(): void
    {
        Mail::fake();
        $this->artisan('rentals:semanal')->assertSuccessful();

        Mail::assertSent(RentalReport::class, function (RentalReport $m) {
            $this->assertSame('Semana de 14/12 a 20/12: 1 entrada, 1 saída', $m->envelope()->subject);
            $html = $m->render();
            $this->assertStringContainsString('Kit 202 — Ana', $html);
            $this->assertStringContainsString('Kit 105 — Bruno', $html);
            $this->assertCount(1, $m->attachments());
            $this->assertStringStartsWith('%PDF', $m->files[0]['content']);

            return true;
        });
    }

    public function test_monthly_closes_last_month_with_attachments(): void
    {
        Mail::fake();
        Carbon::setTestNow('2026-12-01 08:00');
        $this->artisan('rentals:mensal')->assertSuccessful();

        Mail::assertSent(RentalReport::class, function (RentalReport $m) {
            $this->assertSame('Novembro de 2026: entrou R$ 1.580,00', $m->envelope()->subject);
            $html = $m->render();
            $this->assertStringContainsString('R$ 80,00', $html); // extras à parte
            $this->assertStringContainsString('Kit 105', $html); // Bruno sem pagamento
            $this->assertSame(['alugueis-2026-11.pdf', 'relacao-2026-11.xlsx', 'alugueis-2026.xlsx'], array_column($m->files, 'name'));

            return true;
        });
    }

    public function test_panel_downloads_pdf_and_year_sheet(): void
    {
        Sanctum::actingAs($this->user);

        $pdf = $this->get('/api/kitnets/relatorio-pdf?month=2026-11')->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $xlsx = $this->get('/api/kitnets/planilha-ano?year=2026')->assertOk();
        $this->assertStringContainsString('alugueis-2026.xlsx', $xlsx->headers->get('content-disposition'));
    }
}
