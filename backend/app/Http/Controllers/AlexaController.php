<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Alexa\AlexaRequestVerifier;
use App\Services\Alexa\KitnetsSkill;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Endpoint HTTPS da skill da Alexa. Não usa login do site: quem autoriza é a
 * assinatura da Amazon + o ID da skill + (opcional) a lista de contas Alexa.
 */
class AlexaController extends Controller
{
    public function __invoke(Request $request, AlexaRequestVerifier $verifier, KitnetsSkill $skill): JsonResponse
    {
        $skillId = config('services.alexa.skill_id');
        if (! $skillId) {
            return response()->json(['message' => 'Skill da Alexa não configurada.'], 503);
        }

        if (config('services.alexa.verify_signature', true)) {
            try {
                $verifier->verify(
                    $request->getContent(),
                    $request->header('SignatureCertChainUrl'),
                    $request->header('Signature-256'),
                    $request->input('request.timestamp'),
                );
            } catch (RuntimeException $e) {
                Log::warning('Alexa: requisição recusada', ['motivo' => $e->getMessage()]);

                return response()->json(['message' => 'Requisição inválida.'], 400);
            }
        }

        $envelope = $request->json()->all();
        $appId = data_get($envelope, 'context.System.application.applicationId')
            ?? data_get($envelope, 'session.application.applicationId');
        if ($appId !== $skillId) {
            Log::warning('Alexa: skill desconhecida', ['applicationId' => $appId]);

            return response()->json(['message' => 'Skill desconhecida.'], 400);
        }

        $alexaUser = data_get($envelope, 'context.System.user.userId') ?? data_get($envelope, 'session.user.userId');
        $allowed = array_filter(array_map('trim', explode(',', (string) config('services.alexa.allowed_user_ids'))));
        if ($allowed && ! in_array($alexaUser, $allowed, true)) {
            Log::warning('Alexa: conta não autorizada', ['userId' => $alexaUser]);

            return response()->json($this->speak('Esta conta da Alexa não tem acesso às kitnets.'));
        }

        $owner = $this->owner();
        if (! $owner) {
            return response()->json($this->speak('Ainda não há kitnets cadastradas.'));
        }

        $reply = $skill->handle($envelope, $owner);
        // Diagnóstico sem dados pessoais: tipo do pedido, intenção e o que foi respondido.
        Log::warning('alexa', [
            'type' => data_get($envelope, 'request.type'),
            'intent' => data_get($envelope, 'request.intent.name'),
            'dialog' => data_get($envelope, 'request.dialogState'),
            'reason' => data_get($envelope, 'request.reason'),
            'error' => data_get($envelope, 'request.error.message'),
            'said' => data_get($reply, 'response.outputSpeech.text'),
        ]);

        return response()->json($reply);
    }

    private function owner(): ?User
    {
        $email = config('services.alexa.owner_email');
        if ($email) {
            return User::where('email', $email)->first();
        }

        return User::whereHas('apartments')->orderBy('id')->first();
    }

    /** @return array<string, mixed> */
    private function speak(string $text): array
    {
        return ['version' => '1.0', 'response' => [
            'outputSpeech' => ['type' => 'PlainText', 'text' => $text],
            'shouldEndSession' => true,
        ]];
    }
}
