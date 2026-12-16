<?php

namespace App\Services\Alexa;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Confere se a requisição veio mesmo da Alexa, como a Amazon exige de quem
 * hospeda o próprio endpoint:
 * https://developer.amazon.com/en-US/docs/alexa/custom-skills/host-a-custom-skill-as-a-web-service.html
 *
 *  1. URL do certificado em s3.amazonaws.com/echo.api/ (https, porta 443);
 *  2. certificado válido hoje, emitido para echo-api.amazon.com e com cadeia confiável;
 *  3. assinatura SHA-256 do corpo bate com o certificado;
 *  4. timestamp com no máximo 150 segundos de diferença.
 */
class AlexaRequestVerifier
{
    private const MAX_SKEW_SECONDS = 150;

    public function verify(string $body, ?string $certUrl, ?string $signature, ?string $timestamp): void
    {
        if (! $certUrl || ! $signature) {
            throw new RuntimeException('Cabeçalhos de assinatura ausentes.');
        }
        if (! self::isValidCertUrl($certUrl)) {
            throw new RuntimeException('URL de certificado inválida.');
        }

        $certs = $this->certificates($certUrl);
        $leaf = $certs[0];
        $info = openssl_x509_parse($leaf);
        if (! $info) {
            throw new RuntimeException('Certificado ilegível.');
        }

        $now = \Illuminate\Support\Carbon::now()->getTimestamp();
        if ($now < $info['validFrom_time_t'] || $now > $info['validTo_time_t']) {
            throw new RuntimeException('Certificado fora da validade.');
        }

        $san = $info['extensions']['subjectAltName'] ?? '';
        if (! preg_match('/(^|,\s*)DNS:echo-api\.amazon\.com(\s*,|$)/', $san)) {
            throw new RuntimeException('Certificado não é da Alexa.');
        }

        $this->assertTrustedChain($leaf, array_slice($certs, 1));

        $key = openssl_pkey_get_public($leaf);
        $decoded = base64_decode($signature, true);
        if (! $key || $decoded === false || openssl_verify($body, $decoded, $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw new RuntimeException('Assinatura não confere.');
        }

        if (! self::isFresh($timestamp, $now)) {
            throw new RuntimeException('Requisição antiga demais.');
        }
    }

    public static function isValidCertUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! $parts || ! isset($parts['scheme'], $parts['host'], $parts['path'])) {
            return false;
        }
        if (strtolower($parts['scheme']) !== 'https' || strtolower($parts['host']) !== 's3.amazonaws.com') {
            return false;
        }
        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            return false;
        }

        // Normaliza "/echo.api/../x" antes de conferir o prefixo (case-sensitive).
        $segments = [];
        foreach (explode('/', $parts['path']) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($segments);

                continue;
            }
            $segments[] = $seg;
        }

        return ($segments[0] ?? null) === 'echo.api';
    }

    public static function isFresh(?string $timestamp, ?int $now = null): bool
    {
        if (! $timestamp || ($ts = strtotime($timestamp)) === false) {
            return false;
        }

        return abs(($now ?? \Illuminate\Support\Carbon::now()->getTimestamp()) - $ts) <= self::MAX_SKEW_SECONDS;
    }

    /**
     * @return string[] PEMs, o primeiro é o do endpoint
     */
    private function certificates(string $url): array
    {
        $pem = Cache::remember('alexa-cert:'.sha1($url), 3600, function () use ($url) {
            $response = Http::timeout(5)->get($url);
            if (! $response->successful()) {
                throw new RuntimeException('Não consegui baixar o certificado.');
            }

            return $response->body();
        });

        preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $pem, $m);
        if (empty($m[0])) {
            throw new RuntimeException('Cadeia de certificados vazia.');
        }

        return $m[0];
    }

    /** @param  string[]  $intermediates */
    private function assertTrustedChain(string $leaf, array $intermediates): void
    {
        $caFiles = array_values(array_filter([
            config('services.alexa.ca_bundle'),
            openssl_get_cert_locations()['default_cert_file'] ?? null,
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/ssl/cert.pem',
            '/etc/pki/tls/certs/ca-bundle.crt',
        ], fn ($f) => $f && is_readable($f)));

        if (! $caFiles) {
            throw new RuntimeException('Nenhum arquivo de autoridades certificadoras disponível.');
        }

        if (! $intermediates) {
            $ok = openssl_x509_checkpurpose($leaf, X509_PURPOSE_ANY, [$caFiles[0]]);
        } else {
            $untrusted = tempnam(sys_get_temp_dir(), 'alexa-chain');
            file_put_contents($untrusted, implode("\n", $intermediates));
            try {
                $ok = openssl_x509_checkpurpose($leaf, X509_PURPOSE_ANY, [$caFiles[0]], $untrusted);
            } finally {
                @unlink($untrusted);
            }
        }

        if ($ok !== true) {
            throw new RuntimeException('Cadeia de certificados não confiável.');
        }
    }
}
