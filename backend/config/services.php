<?php

return [
    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'rentals' => [
        'digest_email' => env('RENTALS_DIGEST_EMAIL'),
    ],

    'alexa' => [
        // ID da skill (amzn1.ask.skill....). Sem ele o endpoint fica desligado.
        'skill_id' => env('ALEXA_SKILL_ID'),
        // Conta do site dona das kitnets; vazio = primeiro usuário com kitnets.
        'owner_email' => env('ALEXA_OWNER_EMAIL'),
        // userIds da Alexa autorizados, separados por vírgula; vazio = qualquer um da skill.
        'allowed_user_ids' => env('ALEXA_ALLOWED_USER_IDS'),
        'verify_signature' => env('ALEXA_VERIFY_SIGNATURE', true),
        'ca_bundle' => env('ALEXA_CA_BUNDLE'),
    ],

    'classifier' => [
        'url' => env('CLASSIFIER_URL', 'http://classifier:8000'),
    ],
];
