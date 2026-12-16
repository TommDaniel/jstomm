<?php

namespace Tests\Feature;

use App\Models\Apartment;
use App\Models\Booking;
use App\Models\User;
use App\Services\Alexa\AlexaRequestVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AlexaSkillTest extends TestCase
{
    use RefreshDatabase;

    private const SKILL = 'amzn1.ask.skill.teste';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 10:00:00');
        config([
            'services.alexa.skill_id' => self::SKILL,
            'services.alexa.verify_signature' => false,
            'services.alexa.allowed_user_ids' => null,
            'services.alexa.owner_email' => 'vo@example.com',
        ]);
        $this->owner = User::factory()->create(['email' => 'vo@example.com']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function kit(string $code): Apartment
    {
        return Apartment::factory()->create(['user_id' => $this->owner->id, 'name' => 'kitnet', 'code' => $code]);
    }

    /** @param  array<string, string|null>  $slots */
    private function intent(string $name, array $slots = [], string $confirmation = 'NONE', string $user = 'amzn1.ask.account.vo'): array
    {
        $s = [];
        foreach ($slots as $k => $v) {
            $s[$k] = ['name' => $k, 'value' => $v, 'confirmationStatus' => 'NONE'];
        }

        return [
            'version' => '1.0',
            'context' => ['System' => [
                'application' => ['applicationId' => self::SKILL],
                'user' => ['userId' => $user],
            ]],
            'request' => [
                'type' => 'IntentRequest',
                'requestId' => 'r1',
                'timestamp' => now()->toIso8601String(),
                'locale' => 'pt-BR',
                'dialogState' => 'IN_PROGRESS',
                'intent' => ['name' => $name, 'confirmationStatus' => $confirmation, 'slots' => $s],
            ],
        ];
    }

    private function speech($response): string
    {
        return (string) $response->json('response.outputSpeech.text');
    }

    public function test_lists_vacant_and_occupied_kits(): void
    {
        $this->kit('101');
        $this->kit('103');
        $k = $this->kit('202');
        Booking::factory()->create(['apartment_id' => $k->id, 'check_in' => '2026-12-01', 'check_out' => '2027-01-20']);

        $vagos = $this->postJson('/api/alexa', $this->intent('KitsVagosIntent'))->assertOk();
        $this->assertSame('Estão vagos 2 kits: 101 e 103.', $this->speech($vagos));

        $ocupados = $this->postJson('/api/alexa', $this->intent('KitsOcupadosIntent'))->assertOk();
        $this->assertSame('Um kit ocupado: o 202 até 20 de janeiro de 2027.', $this->speech($ocupados));
    }

    public function test_other_properties_stay_out_of_kit_lists(): void
    {
        $this->kit('101');
        Apartment::factory()->create(['user_id' => $this->owner->id, 'name' => 'apto', 'property' => 'Andradas 853', 'code' => '102']);

        $this->postJson('/api/alexa', $this->intent('KitsVagosIntent'))
            ->assertJsonPath('response.outputSpeech.text', 'Só um kit está vago: o 101.');
        $this->postJson('/api/alexa', $this->intent('ResumoIntent'))
            ->assertJsonPath('response.outputSpeech.text', 'Nas kitnets, hoje são 0 ocupados e 1 vagos. Nos outros imóveis, está vago: Andradas 853 102.');
    }

    public function test_rent_asks_confirmation_then_saves(): void
    {
        $k = $this->kit('202');
        $slots = ['kit' => '202', 'dataFim' => '2027-01-20', 'valor' => '900', 'nome' => null];

        $ask = $this->postJson('/api/alexa', $this->intent('AlugarKitIntent', $slots))->assertOk();
        $this->assertSame('Dialog.ConfirmIntent', $ask->json('response.directives.0.type'));
        $this->assertSame('Vou lançar o kit 202 alugado de hoje até 20 de janeiro de 2027, por 900 reais por mês. Confirma?', $this->speech($ask));
        $this->assertSame(0, $k->bookings()->count());

        $done = $this->postJson('/api/alexa', $this->intent('AlugarKitIntent', $slots, 'CONFIRMED'))->assertOk();
        $this->assertSame('Pronto! Kit 202 ocupado até 20 de janeiro de 2027.', $this->speech($done));
        $b = $k->bookings()->first();
        $this->assertSame('2026-12-15', $b->check_in->toDateString());
        $this->assertSame('2027-01-20', $b->check_out->toDateString());
        $this->assertEquals(900, $b->price_per_period);
        $this->assertSame('mensal', $b->rental_type);
    }

    public function test_rent_denied_saves_nothing(): void
    {
        $k = $this->kit('202');
        $res = $this->postJson('/api/alexa', $this->intent('AlugarKitIntent', ['kit' => '202', 'dataFim' => '2027-01-20', 'valor' => '900'], 'DENIED'));

        $this->assertSame('Tudo bem, não salvei nada.', $this->speech($res));
        $this->assertSame(0, $k->bookings()->count());
    }

    public function test_rent_unknown_kit_asks_again(): void
    {
        $this->kit('202');
        $res = $this->postJson('/api/alexa', $this->intent('AlugarKitIntent', ['kit' => '909', 'dataFim' => '2027-01-20', 'valor' => '900']));

        $this->assertSame('Dialog.ElicitSlot', $res->json('response.directives.0.type'));
        $this->assertSame('kit', $res->json('response.directives.0.slotToElicit'));
        $this->assertArrayNotHasKey('value', $res->json('response.directives.0.updatedIntent.slots.kit'));
    }

    public function test_rent_missing_value_elicits_it(): void
    {
        $this->kit('202');
        $res = $this->postJson('/api/alexa', $this->intent('AlugarKitIntent', ['kit' => '202', 'dataFim' => '2027-01', 'valor' => null]));

        $this->assertSame('valor', $res->json('response.directives.0.slotToElicit'));
    }

    public function test_rent_refuses_when_kit_is_taken(): void
    {
        $k = $this->kit('202');
        Booking::factory()->create(['apartment_id' => $k->id, 'check_in' => '2026-12-01', 'check_out' => '2027-01-05']);

        $res = $this->postJson('/api/alexa', $this->intent('AlugarKitIntent', ['kit' => '202', 'dataFim' => '2027-02-20', 'valor' => '900'], 'CONFIRMED'));

        $this->assertStringContainsString('já está alugado', $this->speech($res));
        $this->assertSame(1, $k->bookings()->count());
    }

    public function test_vacate_and_receive_with_confirmation(): void
    {
        $k = $this->kit('202');
        Booking::factory()->create(['apartment_id' => $k->id, 'check_in' => '2026-12-01', 'check_out' => null, 'rental_type' => 'mensal']);

        $this->postJson('/api/alexa', $this->intent('ReceberIntent', ['kit' => '202', 'valor' => '900.5'], 'CONFIRMED'))
            ->assertJsonPath('response.outputSpeech.text', 'Pronto! Recebimento de 900 reais e 50 centavos do kit 202 registrado.');

        $this->postJson('/api/alexa', $this->intent('VagarKitIntent', ['kit' => '202']))
            ->assertJsonPath('response.directives.0.type', 'Dialog.ConfirmIntent');
        $this->postJson('/api/alexa', $this->intent('VagarKitIntent', ['kit' => '202'], 'CONFIRMED'))
            ->assertJsonPath('response.outputSpeech.text', 'Pronto! Kit 202 vago.');

        $this->assertSame('2026-12-14', $k->bookings()->first()->check_out->toDateString());
    }

    public function test_rejects_other_skill_and_unlisted_accounts(): void
    {
        $this->kit('101');
        $env = $this->intent('KitsVagosIntent');
        $env['context']['System']['application']['applicationId'] = 'amzn1.ask.skill.outra';
        $this->postJson('/api/alexa', $env)->assertStatus(400);

        config(['services.alexa.allowed_user_ids' => 'amzn1.ask.account.vo']);
        $res = $this->postJson('/api/alexa', $this->intent('KitsVagosIntent', [], 'NONE', 'amzn1.ask.account.estranho'));
        $this->assertSame('Esta conta da Alexa não tem acesso às kitnets.', $this->speech($res));
        $this->postJson('/api/alexa', $this->intent('KitsVagosIntent'))->assertJsonPath('response.outputSpeech.text', 'Só um kit está vago: o 101.');
    }

    public function test_requires_signature_when_enabled(): void
    {
        config(['services.alexa.verify_signature' => true]);

        $this->postJson('/api/alexa', $this->intent('KitsVagosIntent'))->assertStatus(400);
    }

    public function test_disabled_without_skill_id(): void
    {
        config(['services.alexa.skill_id' => null]);

        $this->postJson('/api/alexa', $this->intent('KitsVagosIntent'))->assertStatus(503);
    }

    public function test_cert_url_rules(): void
    {
        $ok = [
            'https://s3.amazonaws.com/echo.api/echo-api-cert.pem',
            'https://s3.amazonaws.com:443/echo.api/echo-api-cert.pem',
            'https://s3.amazonaws.com/echo.api/../echo.api/echo-api-cert.pem',
            'HTTPS://S3.AMAZONAWS.COM/echo.api/echo-api-cert.pem',
        ];
        $bad = [
            'http://s3.amazonaws.com/echo.api/echo-api-cert.pem',
            'https://notamazon.com/echo.api/echo-api-cert.pem',
            'https://s3.amazonaws.com/EcHo.aPi/echo-api-cert.pem',
            'https://s3.amazonaws.com/invalid.path/echo-api-cert.pem',
            'https://s3.amazonaws.com:563/echo.api/echo-api-cert.pem',
            'https://s3.amazonaws.com/echo.api/../x/echo-api-cert.pem',
        ];
        foreach ($ok as $u) {
            $this->assertTrue(AlexaRequestVerifier::isValidCertUrl($u), $u);
        }
        foreach ($bad as $u) {
            $this->assertFalse(AlexaRequestVerifier::isValidCertUrl($u), $u);
        }
        $this->assertTrue(AlexaRequestVerifier::isFresh(now()->subSeconds(100)->toIso8601String()));
        $this->assertFalse(AlexaRequestVerifier::isFresh(now()->subSeconds(200)->toIso8601String()));
    }

    public function test_move_booking_by_voice(): void
    {
        $k101 = $this->kit('101');
        $k106 = $this->kit('106');
        $b = Booking::factory()->create(['apartment_id' => $k101->id, 'check_in' => '2026-12-18', 'check_out' => '2026-12-20', 'platform' => 'airbnb', 'tenant_name' => 'Hóspede Airbnb']);

        $ask = $this->postJson('/api/alexa', $this->intent('TrocarKitIntent', ['origem' => '101', 'destino' => '106']));
        $this->assertSame('Vou passar a reserva do Airbnb de 18 de dezembro a 20 de dezembro do kit 101 para o kit 106. Confirma?', $this->speech($ask));

        $this->postJson('/api/alexa', $this->intent('TrocarKitIntent', ['origem' => '101', 'destino' => '106'], 'CONFIRMED'))
            ->assertJsonPath('response.outputSpeech.text', 'Pronto! A reserva agora está no kit 106.');
        $this->assertSame($k106->id, $b->fresh()->apartment_id);
    }
}
