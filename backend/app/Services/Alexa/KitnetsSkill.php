<?php

namespace App\Services\Alexa;

use App\Models\Apartment;
use App\Models\User;
use App\Services\Rentals\OccupancyService;
use App\Services\Rentals\QuickRentalService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Lógica da skill "sistema kitnets" (Alexa, pergunta pro sistema kitnets…). Recebe o JSON da Alexa e devolve a resposta.
 *
 * Toda ação que grava algo passa por Dialog.ConfirmIntent: a Alexa repete o que
 * entendeu e só grava com "sim". Os textos são curtos e falam número de kit,
 * data por extenso e valor em reais.
 */
class KitnetsSkill
{
    public function __construct(
        private OccupancyService $occupancy,
        private QuickRentalService $quick,
    ) {}

    /**
     * @param  array<string, mixed>  $envelope
     * @return array<string, mixed>
     */
    public function handle(array $envelope, User $owner): array
    {
        $request = $envelope['request'] ?? [];

        return match ($request['type'] ?? null) {
            'LaunchRequest' => $this->ask(
                'Oi! Você pode dizer, por exemplo: quais kits estão vagos. Ou: aluguei o kit 202 até 20 de janeiro por 900 reais. O que vai ser?',
                'Pode perguntar quais kits estão vagos, ou lançar um aluguel.'
            ),
            'IntentRequest' => $this->intent($request, $owner),
            'SessionEndedRequest' => ['version' => '1.0', 'response' => new \stdClass],
            default => $this->tell('Desculpe, não entendi.'),
        };
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private function intent(array $request, User $owner): array
    {
        $intent = $request['intent'] ?? [];

        return match ($intent['name'] ?? null) {
            'KitsVagosIntent' => $this->listVacant($owner),
            'KitsOcupadosIntent' => $this->listOccupied($owner),
            'ResumoIntent' => $this->summary($owner),
            'SituacaoKitIntent' => $this->kitStatus($intent, $owner),
            'AlugarKitIntent' => $this->rent($request, $intent, $owner),
            'VagarKitIntent' => $this->vacate($request, $intent, $owner),
            'ReceberIntent' => $this->receive($request, $intent, $owner),
            'TrocarKitIntent' => $this->move($intent, $owner),
            'AMAZON.HelpIntent' => $this->ask(
                'Você pode perguntar: quais kits estão vagos, quais estão ocupados, ou como está o kit 202. '
                .'Para lançar, diga: aluguei o kit 202 até 20 de janeiro por 900 reais. '
                .'Quando alguém sair, diga: o kit 202 vagou. Para pagamento: recebi 900 reais do kit 202. '
                .'E se o hóspede do Airbnb ficou em outro kit: troca o kit 101 para o 106.',
                'O que você quer fazer?'
            ),
            'AMAZON.StopIntent', 'AMAZON.CancelIntent', 'AMAZON.NoIntent', 'AMAZON.NavigateHomeIntent' => $this->tell('Até logo!'),
            default => $this->ask(
                'Não entendi. Pode perguntar quais kits estão vagos, ou dizer: aluguei o kit 202 até 20 de janeiro por 900 reais.',
                'O que você quer fazer?'
            ),
        };
    }

    // ── consultas ────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function listVacant(User $owner): array
    {
        $vagos = $this->kits($owner)->where('status', OccupancyService::VAGO);
        if ($vagos->isEmpty()) {
            return $this->tell('Nenhum kit vago hoje. Todos estão ocupados.');
        }

        $n = $vagos->count();
        $lista = $this->joinList($vagos->map(fn ($k) => $k['code'] ?? $k['name'])->all());

        return $this->tell($n === 1 ? "Só um kit está vago: o {$lista}." : "Estão vagos {$n} kits: {$lista}.");
    }

    /** @return array<string, mixed> */
    private function listOccupied(User $owner): array
    {
        $ocupados = $this->kits($owner)->where('status', OccupancyService::OCUPADO);
        if ($ocupados->isEmpty()) {
            return $this->tell('Nenhum kit ocupado hoje.');
        }

        $partes = $ocupados->map(function ($k) {
            $kit = $k['code'] ?? $k['name'];

            return $k['until'] ? "o {$kit} até {$this->spokenDate(Carbon::parse($k['until']))}" : "o {$kit}, sem data de saída";
        })->all();

        $n = count($partes);

        return $this->tell(($n === 1 ? 'Um kit ocupado: ' : "Estão ocupados {$n} kits: ").$this->joinList($partes).'.');
    }

    /** @return array<string, mixed> */
    private function summary(User $owner): array
    {
        $all = $this->snapshot($owner);
        $kits = $this->kits($owner);
        $oc = $kits->where('status', OccupancyService::OCUPADO)->count();
        $va = $kits->where('status', OccupancyService::VAGO)->count();
        $outros = $all->where('property', '!=', Apartment::KITNETS);
        $semana = Carbon::today()->addDays(7);
        $saindo = $kits->filter(fn ($k) => $k['status'] === OccupancyService::OCUPADO
            && $k['until'] && Carbon::parse($k['until'])->lte($semana));

        $fala = $outros->isEmpty()
            ? "Hoje são {$oc} ocupados e {$va} vagos."
            : "Nas kitnets, hoje são {$oc} ocupados e {$va} vagos.";
        if ($saindo->isNotEmpty()) {
            $fala .= ' Saem nos próximos 7 dias: '.$this->joinList($saindo->map(
                fn ($k) => 'o '.($k['code'] ?? $k['name']).' em '.$this->spokenDate(Carbon::parse($k['until']))
            )->all()).'.';
        }

        if ($outros->isNotEmpty()) {
            $ov = $outros->where('status', OccupancyService::VAGO);
            $fala .= $ov->isEmpty()
                ? ' Os outros imóveis estão todos ocupados.'
                : ' Nos outros imóveis, '.($ov->count() === 1 ? 'está vago: ' : 'estão vagos: ')
                    .$this->joinList($ov->map(fn ($k) => $k['label'])->all()).'.';
        }

        return $this->tell($fala);
    }

    /** Só o prédio das kitnets: é o que a Vó chama de "kit". */
    private function kits(User $owner): Collection
    {
        return $this->snapshot($owner)->where('property', Apartment::KITNETS)->values();
    }

    /**
     * @param  array<string, mixed>  $intent
     * @return array<string, mixed>
     */
    private function kitStatus(array $intent, User $owner): array
    {
        $code = $this->slot($intent, 'kit');
        $apt = $code ? $this->occupancy->findByCode($owner, $code) : null;
        if (! $apt) {
            return $this->ask($code ? "Não achei o kit {$code}. Qual o número?" : 'Qual kit?', 'Qual o número do kit?');
        }

        $k = $this->occupancy->statusOf($apt, Carbon::today());
        $fala = match ($k['status']) {
            OccupancyService::OCUPADO => "O kit {$code} está ocupado"
                .($k['until'] ? ' até '.$this->spokenDate(Carbon::parse($k['until'])) : ', sem data de saída')
                .($k['booking']['price_per_period'] ?? null ? ', por '.$this->spokenMoney($k['booking']['price_per_period']).($k['booking']['rental_type'] === 'mensal' ? ' por mês' : ' por dia') : '')
                .'.',
            OccupancyService::BLOQUEADO => "O kit {$code} está bloqueado no Airbnb hoje.",
            default => "O kit {$code} está vago"
                .($k['vacant_since'] ? ' desde '.$this->spokenDate(Carbon::parse($k['vacant_since'])) : '')
                .'.',
        };
        if ($k['status'] === OccupancyService::VAGO && $k['next_booking']) {
            $fala .= ' A próxima entrada é em '.$this->spokenDate(Carbon::parse($k['next_booking']['check_in'])).'.';
        }

        return $this->tell($fala);
    }

    // ── ações (sempre com confirmação) ───────────────────────────────────

    /**
     * @param  array<string, mixed>  $request
     * @param  array<string, mixed>  $intent
     * @return array<string, mixed>
     */
    private function rent(array $request, array $intent, User $owner): array
    {
        $code = $this->slot($intent, 'kit');
        $dateRaw = $this->slot($intent, 'dataFim');
        $valueRaw = $this->slot($intent, 'valor');
        $name = $this->slot($intent, 'nome');

        if (! $code) {
            return $this->elicit($intent, 'kit', 'Qual o número do kit?');
        }
        $apt = $this->occupancy->findByCode($owner, $code);
        if (! $apt) {
            return $this->elicit($this->clearSlot($intent, 'kit'), 'kit', "Não achei o kit {$code}. Qual o número do kit?");
        }
        if (! $dateRaw) {
            return $this->elicit($intent, 'dataFim', 'Até que dia vai o aluguel?');
        }
        $until = $this->parseDate($dateRaw);
        if (! $until || $until->lt(Carbon::today())) {
            return $this->elicit($this->clearSlot($intent, 'dataFim'), 'dataFim', 'Não entendi a data. Até que dia vai o aluguel? Por exemplo: 20 de janeiro.');
        }
        if ($valueRaw === null || ! is_numeric($valueRaw)) {
            return $this->elicit($intent, 'valor', 'Qual o valor do aluguel por mês, em reais?');
        }
        $value = (float) $valueRaw;

        $conflict = $this->quick->conflictingBooking($apt, Carbon::today(), $until);
        if ($conflict) {
            $ate = $conflict->check_out ? 'até '.$this->spokenDate($conflict->check_out) : 'sem data de saída';

            return $this->tell("O kit {$code} já está alugado nesse período, {$ate}. Se a pessoa saiu, diga primeiro: o kit {$code} vagou.");
        }

        $status = $intent['confirmationStatus'] ?? 'NONE';
        if ($status === 'DENIED') {
            return $this->tell('Tudo bem, não salvei nada.');
        }
        if ($status !== 'CONFIRMED') {
            $quem = $name ? " para {$name}" : '';

            return $this->confirm($intent, "Vou lançar o kit {$code} alugado{$quem} de hoje até "
                .$this->spokenDate($until).', por '.$this->spokenMoney($value).' por mês. Confirma?');
        }

        try {
            $this->quick->rent($apt, Carbon::today(), $until, $value, $name, 'mensal', 'Lançado pela Alexa.');
        } catch (ValidationException $e) {
            return $this->tell(collect($e->errors())->flatten()->first() ?? 'Não consegui salvar.');
        }

        return $this->tell("Pronto! Kit {$code} ocupado até ".$this->spokenDate($until).'.');
    }

    /**
     * @param  array<string, mixed>  $request
     * @param  array<string, mixed>  $intent
     * @return array<string, mixed>
     */
    private function vacate(array $request, array $intent, User $owner): array
    {
        $code = $this->slot($intent, 'kit');
        if (! $code) {
            return $this->elicit($intent, 'kit', 'Qual kit vagou?');
        }
        $apt = $this->occupancy->findByCode($owner, $code);
        if (! $apt) {
            return $this->elicit($this->clearSlot($intent, 'kit'), 'kit', "Não achei o kit {$code}. Qual kit vagou?");
        }
        $k = $this->occupancy->statusOf($apt, Carbon::today());
        if ($k['status'] !== OccupancyService::OCUPADO) {
            return $this->tell("O kit {$code} já está vago.");
        }

        $status = $intent['confirmationStatus'] ?? 'NONE';
        if ($status === 'DENIED') {
            return $this->tell('Tudo bem, não mudei nada.');
        }
        if ($status !== 'CONFIRMED') {
            return $this->confirm($intent, "Vou marcar o kit {$code} como vago a partir de hoje. Confirma?");
        }

        $this->quick->vacate($apt);

        return $this->tell("Pronto! Kit {$code} vago.");
    }

    /**
     * @param  array<string, mixed>  $request
     * @param  array<string, mixed>  $intent
     * @return array<string, mixed>
     */
    private function receive(array $request, array $intent, User $owner): array
    {
        $code = $this->slot($intent, 'kit');
        $valueRaw = $this->slot($intent, 'valor');
        if (! $code) {
            return $this->elicit($intent, 'kit', 'De qual kit foi o pagamento?');
        }
        $apt = $this->occupancy->findByCode($owner, $code);
        if (! $apt) {
            return $this->elicit($this->clearSlot($intent, 'kit'), 'kit', "Não achei o kit {$code}. De qual kit foi o pagamento?");
        }
        if ($valueRaw === null || ! is_numeric($valueRaw) || (float) $valueRaw <= 0) {
            return $this->elicit($intent, 'valor', 'Quanto você recebeu, em reais?');
        }
        $value = (float) $valueRaw;

        $status = $intent['confirmationStatus'] ?? 'NONE';
        if ($status === 'DENIED') {
            return $this->tell('Tudo bem, não salvei nada.');
        }
        if ($status !== 'CONFIRMED') {
            return $this->confirm($intent, 'Vou registrar '.$this->spokenMoney($value)." recebidos hoje do kit {$code}. Confirma?");
        }

        try {
            $this->quick->registerPayment($apt, $value, source: 'alexa');
        } catch (ValidationException $e) {
            return $this->tell(collect($e->errors())->flatten()->first() ?? 'Não consegui salvar.');
        }

        return $this->tell('Pronto! Recebimento de '.$this->spokenMoney($value)." do kit {$code} registrado.");
    }

    /**
     * "Troca o kit 101 para o 106": move a reserva de hoje (ou a próxima) do 101.
     *
     * @param  array<string, mixed>  $intent
     * @return array<string, mixed>
     */
    private function move(array $intent, User $owner): array
    {
        $fromCode = $this->slot($intent, 'origem');
        $toCode = $this->slot($intent, 'destino');
        if (! $fromCode) {
            return $this->elicit($intent, 'origem', 'De qual kit sai a reserva?');
        }
        $from = $this->occupancy->findByCode($owner, $fromCode);
        if (! $from) {
            return $this->elicit($this->clearSlot($intent, 'origem'), 'origem', "Não achei o kit {$fromCode}. De qual kit sai a reserva?");
        }
        if (! $toCode) {
            return $this->elicit($intent, 'destino', 'Para qual kit vai?');
        }
        $to = $this->occupancy->findByCode($owner, $toCode);
        if (! $to) {
            return $this->elicit($this->clearSlot($intent, 'destino'), 'destino', "Não achei o kit {$toCode}. Para qual kit vai?");
        }

        $booking = $this->quick->bookingToMove($from);
        if (! $booking) {
            return $this->tell("O kit {$fromCode} não tem reserva hoje nem nos próximos 60 dias.");
        }

        $periodo = 'de '.$this->spokenDate($booking->check_in)
            .($booking->check_out ? ' a '.$this->spokenDate($booking->check_out) : ', sem data de saída');
        $quem = $booking->platform === 'airbnb' ? 'a reserva do Airbnb' : "a locação de {$booking->tenant_name}";

        $conflict = $this->quick->conflictingBooking($to, $booking->check_in, $booking->check_out, $booking->id);
        if ($conflict) {
            return $this->tell("O kit {$toCode} está ocupado nesse período, então não dá para trocar.");
        }

        $status = $intent['confirmationStatus'] ?? 'NONE';
        if ($status === 'DENIED') {
            return $this->tell('Tudo bem, não mudei nada.');
        }
        if ($status !== 'CONFIRMED') {
            return $this->confirm($intent, "Vou passar {$quem} {$periodo} do kit {$fromCode} para o kit {$toCode}. Confirma?");
        }

        try {
            $this->quick->move($booking, $to);
        } catch (ValidationException $e) {
            return $this->tell(collect($e->errors())->flatten()->first() ?? 'Não consegui trocar.');
        }

        return $this->tell("Pronto! A reserva agora está no kit {$toCode}.");
    }

    // ── fala ─────────────────────────────────────────────────────────────

    public function spokenDate(Carbon $d): string
    {
        $fmt = $d->year === Carbon::today()->year ? 'D [de] MMMM' : 'D [de] MMMM [de] YYYY';
        $out = $d->copy()->locale('pt_BR')->isoFormat($fmt);

        return str_starts_with($out, '1 de ') ? 'primeiro'.substr($out, 1) : $out;
    }

    public function spokenMoney(float $value): string
    {
        $reais = (int) floor($value + 0.0001);
        $centavos = (int) round(($value - $reais) * 100);
        $out = $reais === 1 ? '1 real' : "{$reais} reais";
        if ($centavos > 0) {
            $out .= " e {$centavos} ".($centavos === 1 ? 'centavo' : 'centavos');
        }

        return $out;
    }

    /** @param  string[]  $items */
    private function joinList(array $items): string
    {
        $items = array_values($items);
        if (count($items) <= 1) {
            return $items[0] ?? '';
        }
        $last = array_pop($items);

        return implode(', ', $items).' e '.$last;
    }

    /**
     * AMAZON.DATE pode vir como 2027-01-20, 2027-01 (mês inteiro) ou 2027-W03 (semana).
     */
    public function parseDate(string $raw): ?Carbon
    {
        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
                return Carbon::createFromFormat('!Y-m-d', $raw);
            }
            if (preg_match('/^\d{4}-\d{2}$/', $raw)) {
                return Carbon::createFromFormat('!Y-m', $raw)->endOfMonth()->startOfDay();
            }
            if (preg_match('/^(\d{4})-W(\d{2})$/', $raw, $m)) {
                return Carbon::now()->setISODate((int) $m[1], (int) $m[2], 7)->startOfDay();
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /** @return Collection<int, array<string, mixed>> */
    private function snapshot(User $owner): Collection
    {
        return $this->occupancy->snapshot($owner);
    }

    /** @param  array<string, mixed>  $intent */
    private function slot(array $intent, string $name): ?string
    {
        $v = $intent['slots'][$name]['value'] ?? null;
        if ($v === null || $v === '' || $v === '?') {
            return null;
        }

        return trim((string) $v);
    }

    /**
     * @param  array<string, mixed>  $intent
     * @return array<string, mixed>
     */
    private function clearSlot(array $intent, string $name): array
    {
        unset($intent['slots'][$name]['value'], $intent['slots'][$name]['resolutions']);
        $intent['confirmationStatus'] = 'NONE';

        return $intent;
    }

    // ── respostas ────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function tell(string $text): array
    {
        return $this->response($text, null, true);
    }

    /** @return array<string, mixed> */
    private function ask(string $text, string $reprompt): array
    {
        return $this->response($text, $reprompt, false);
    }

    /**
     * @param  array<string, mixed>  $intent
     * @return array<string, mixed>
     */
    private function elicit(array $intent, string $slot, string $text): array
    {
        $r = $this->response($text, $text, false);
        $r['response']['directives'] = [[
            'type' => 'Dialog.ElicitSlot',
            'slotToElicit' => $slot,
            'updatedIntent' => $this->cleanIntent($intent),
        ]];

        return $r;
    }

    /**
     * @param  array<string, mixed>  $intent
     * @return array<string, mixed>
     */
    private function confirm(array $intent, string $text): array
    {
        $r = $this->response($text, 'Confirma? Diga sim ou não.', false);
        $r['response']['directives'] = [[
            'type' => 'Dialog.ConfirmIntent',
            'updatedIntent' => $this->cleanIntent($intent),
        ]];

        return $r;
    }

    /**
     * @param  array<string, mixed>  $intent
     * @return array<string, mixed>
     */
    private function cleanIntent(array $intent): array
    {
        $out = [
            'name' => $intent['name'],
            'confirmationStatus' => $intent['confirmationStatus'] ?? 'NONE',
            'slots' => new \stdClass,
        ];
        $slots = [];
        foreach ($intent['slots'] ?? [] as $key => $s) {
            $slots[$key] = array_filter([
                'name' => $s['name'] ?? $key,
                'value' => $s['value'] ?? null,
                'confirmationStatus' => $s['confirmationStatus'] ?? 'NONE',
            ], fn ($v) => $v !== null);
        }
        if ($slots) {
            $out['slots'] = $slots;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function response(string $text, ?string $reprompt, bool $end): array
    {
        $response = [
            'outputSpeech' => ['type' => 'PlainText', 'text' => $text],
            'shouldEndSession' => $end,
        ];
        if ($reprompt) {
            $response['reprompt'] = ['outputSpeech' => ['type' => 'PlainText', 'text' => $reprompt]];
        }

        return ['version' => '1.0', 'response' => $response];
    }
}
