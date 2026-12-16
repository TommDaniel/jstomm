<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\User;
use App\Services\Rentals\SpreadsheetImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class SpreadsheetImportTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-16');

        // Mesmo layout da aba 2026 da Vó: B nome, C Nº KIT, D início, E contratado, F..Q meses.
        $book = new Spreadsheet;
        $s = $book->getActiveSheet()->setTitle('2026');
        $s->fromArray(['ALUGUEIS 2026', 'Nº KIT', 'INICIO', 'Vlr contatado', 'JANEIRO', 'FEVEREIRO', 'MARÇO', 'ABRIL', 'MAIO', 'JUNHO', 'JULHO', 'AGOSTO', 'SETEMBRO', 'OUTUBRO', 'NOVEMBRO', 'DEZEMBRO', 'TOTAL'], null, 'B4');
        $rows = [
            // nome, kit, início, contratado, jan..nov
            ['ARBY EM BY/diarios', 102, null, null, [4000, 3500]],
            ['FULANO', 105, '2026-06-01', 1500, [1680, null, 1680, null, null, 1680]],
            ['MARIA ACADEMIA', 305, '2025-11-20', 1250, [1250, 2500, null, 1250, 1250, 1250, 1250, 1250, 1250, 1250, 1300]],
            ['SUSANA APTO ANDRADAS 853', 102, '2023-10-31', 1950, [2224.74, 2224.74, 22224.74, 2224.74]],
            ['JESSICA NOVA ERA', 1, '2024-06-15', 2950, [2950]],
        ];
        $r = 5;
        foreach ($rows as [$name, $kit, $start, $contract, $months]) {
            $s->setCellValue("B{$r}", $name)->setCellValue("C{$r}", $kit)->setCellValue("E{$r}", $contract);
            if ($start) {
                $s->setCellValue("D{$r}", ExcelDate::PHPToExcel(new \DateTime($start)));
            }
            foreach ($months as $i => $v) {
                if ($v !== null) {
                    $s->setCellValue(chr(ord('F') + $i).$r, $v);
                }
            }
            $r++;
        }
        $s->setCellValue("F{$r}", "=SUM(F5:F".($r - 1).')');
        // Abaixo do total: inquilino anterior do 105 (mesmos valores de jan/mar).
        $s->fromArray(['ANTIGO DO 105', 105, '2025-11-01', 1500, 1680, null, 1680], null, 'B'.($r + 1));

        $this->file = tempnam(sys_get_temp_dir(), 'vo').'.xlsx';
        (new Xlsx($book))->save($this->file);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    public function test_importa_imoveis_locacoes_e_recebimentos(): void
    {
        $user = User::factory()->create();
        foreach (['102', '105', '302'] as $c) {
            $user->apartments()->create(['code' => $c, 'name' => 'kitnet']);
        }

        $importer = app(SpreadsheetImporter::class);
        $plan = $importer->plan($this->file, [2026]);
        $result = $importer->apply($user, $plan);

        // 302 não está na planilha e não tem nada: sai. 305, Andradas 102 e Nova Era entram.
        $this->assertSame('302', $result['kits_removidos_codigos']);
        $this->assertDatabaseHas('apartments', ['user_id' => $user->id, 'property' => 'Andradas 853', 'code' => '102']);
        $this->assertDatabaseHas('apartments', ['user_id' => $user->id, 'property' => 'Nova Era', 'code' => '1']);
        $this->assertDatabaseHas('apartments', ['user_id' => $user->id, 'property' => 'Kitnets', 'code' => '305']);

        // Digitação: 22.224,74 vira 2.224,74.
        $this->assertSame(['Andradas 853 102, 03/2026: 22.224,74 → 2.224,74'], $plan['corrections']);

        // 105: jan e mar ficam com o inquilino anterior (linha abaixo do total), sem contar duas vezes.
        $k105 = $user->apartments()->where('property', 'Kitnets')->where('code', '105')->first();
        $this->assertEqualsWithDelta(1680 * 3, (float) $k105->payments()->sum('amount'), 0.01);
        $this->assertSame(['ANTIGO DO 105', 'FULANO'], $k105->bookings()->orderBy('check_in')->pluck('tenant_name')->all());
        // Fulano só pagou junho: saiu no fim de junho.
        $this->assertSame('2026-06-30', $k105->bookings()->where('tenant_name', 'FULANO')->first()->check_out->toDateString());

        // Recebido acima do contratado vira extras; 2x o contratado é dois meses juntos.
        $junho = $k105->payments()->whereDate('paid_at', '2026-06-01')->get();
        $this->assertEqualsWithDelta(1500, (float) $junho->firstWhere('category', Payment::ALUGUEL)->amount, 0.01);
        $this->assertEqualsWithDelta(180, (float) $junho->firstWhere('category', Payment::EXTRAS)->amount, 0.01);
        $k305 = $user->apartments()->where('code', '305')->first();
        $this->assertSame(0, $k305->payments()->whereDate('paid_at', '2026-02-01')->where('category', Payment::EXTRAS)->count());

        // 305 pagou novembro: continua ocupado. Airbnb do 102 entra só como recebimento.
        $this->assertNull($k305->bookings()->first()->check_out);
        $k102 = $user->apartments()->where('property', 'Kitnets')->where('code', '102')->first();
        $this->assertSame(0, $k102->bookings()->count());
        $this->assertEqualsWithDelta(7500, (float) $k102->payments()->sum('amount'), 0.01);

        // Reimportar não duplica.
        $importer->apply($user, $importer->plan($this->file, [2026]));
        $this->assertEqualsWithDelta(7500, (float) $k102->payments()->sum('amount'), 0.01);
        $this->assertSame(2, $k105->bookings()->count());
    }

    public function test_comando_sem_aplicar_nao_grava(): void
    {
        $user = User::factory()->create();
        $user->apartments()->create(['code' => '105', 'name' => 'kitnet']);

        $this->artisan('kitnets:importar-planilha', ['arquivo' => $this->file, '--anos' => '2026'])
            ->expectsOutputToContain('Nada foi gravado')
            ->assertSuccessful();

        $this->assertSame(0, Payment::count());
    }
}
