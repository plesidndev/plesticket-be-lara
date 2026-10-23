<?php

namespace App\Services\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use JsonException;

class BriSnapClient
{
    public static function json(array $body): string
    {
        return json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public static function signature(string $method, string $path, string $token, string $body, string $timestamp, string $secret): string
    {
        $payload = strtoupper($method).':'.$path.':'.$token.':'.hash('sha256', $body).':'.$timestamp;

        return base64_encode(hash_hmac('sha512', $payload, $secret, true));
    }

    public function required(string $key): string
    {
        $value = config('bri.'.$key);
        if (! is_string($value) || trim($value) === '') {
            throw new PaymentGatewayException("BRI configuration {$key} is missing.");
        }

        return $value;
    }

    public function post(string $path, array $payload): array
    {
        return $this->request('POST', $path, $payload);
    }

    public function request(string $method, string $path, array $payload): array
    {
        $secret = $this->required('client_secret');
        $partnerId = $this->required('partner_id');
        $token = $this->accessToken();
        $timestamp = now('UTC')->format('Y-m-d\TH:i:s.vP');
        $body = self::json($payload);
        $externalId = DB::table('bri_api_requests')->insertGetId(['created_at' => now()]);
        if ($externalId > 999999999) {
            throw new PaymentGatewayException('BRI external ID sequence is exhausted.');
        }

        return $this->send($path, $body, [
            'Authorization' => 'Bearer '.$token,
            'X-TIMESTAMP' => $timestamp,
            'X-SIGNATURE' => self::signature($method, $path, $token, $body, $timestamp, $secret),
            'X-PARTNER-ID' => $partnerId,
            'CHANNEL-ID' => $this->required('channel_id'),
            // The BRIVA WS profile specifies nine numeric characters.
            'X-EXTERNAL-ID' => str_pad((string) $externalId, 9, '0', STR_PAD_LEFT),
        ], true, $method);
    }

    public function accessToken(): string
    {
        $clientId = $this->required('client_id');
        $keyPath = $this->required('private_key_path');
        $cacheKey = 'bri:outbound-token:'.hash('sha256', config('bri.base_url').'|'.$clientId.'|'.$keyPath);
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $timestamp = now('UTC')->format('Y-m-d\TH:i:s.vP');
        $key = is_readable($keyPath) ? @openssl_pkey_get_private(file_get_contents($keyPath)) : false;
        if (! $key || ! openssl_sign($clientId.'|'.$timestamp, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new PaymentGatewayException('BRI private key is invalid or unreadable.');
        }
        $body = $this->send('/snap/v1.0/access-token/b2b', self::json(['grantType' => 'client_credentials']), [
            'X-CLIENT-KEY' => $clientId,
            'X-TIMESTAMP' => $timestamp,
            'X-SIGNATURE' => base64_encode($signature),
        ], false);
        if (! is_string($body['accessToken'] ?? null) || $body['accessToken'] === '' || (int) ($body['expiresIn'] ?? 0) <= 0) {
            throw new PaymentGatewayException('BRI returned an invalid access token response.');
        }
        Cache::put($cacheKey, $body['accessToken'], max(1, (int) $body['expiresIn'] - 30));

        return $body['accessToken'];
    }

    private function send(string $path, string $body, array $headers, bool $requireCode = true, string $method = 'POST'): array
    {
        try {
            $response = Http::acceptJson()->timeout((int) config('bri.timeout', 9))
                ->withHeaders($headers)->withBody($body, 'application/json')
                ->send($method, rtrim($this->required('base_url'), '/').$path);
        } catch (ConnectionException $e) {
            // Never automatically retry charge creation: the bank may have
            // accepted it before the connection was lost.
            throw new PaymentGatewayException('BRI is unreachable; reconcile this attempt before retrying.', ['path' => $path, 'uncertain' => $requireCode]);
        }
        $result = $response->json();
        if (! $response->successful() || ! is_array($result)
            || ($requireCode && (! is_string($result['responseCode'] ?? null) || ! preg_match('/^200\d{2}00$/D', $result['responseCode'])))) {
            throw new PaymentGatewayException('BRI could not complete the request.', [
                'path' => $path, 'http_status' => $response->status(),
                'response_code' => is_array($result) ? ($result['responseCode'] ?? null) : null,
                'uncertain' => $requireCode && (! in_array($response->status(), [400, 401, 403, 404, 409, 429], true)
                    || ! is_array($result) || ! is_string($result['responseCode'] ?? null)),
            ]);
        }

        return $result;
    }

    public function freshTimestamp(?string $timestamp): bool
    {
        if (! is_string($timestamp) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,3})?(?:Z|[+-]\d{2}:\d{2})$/D', $timestamp)) {
            return false;
        }
        try {
            return abs(Carbon::parse($timestamp)->getTimestamp() - now()->getTimestamp()) <= (int) config('bri.timestamp_tolerance', 300);
        } catch (\Throwable) {
            return false;
        }
    }

    public function issueCallbackToken(Request $request): ?string
    {
        $client = config('bri.callback_client_id');
        $keyPath = config('bri.callback_public_key_path');
        $timestamp = $request->header('X-TIMESTAMP');
        $signature = base64_decode($request->header('X-SIGNATURE', ''), true);
        if (! is_string($client) || $client === '' || ! is_string($keyPath) || ! is_readable($keyPath)
            || $request->header('X-CLIENT-KEY') !== $client || ! $this->freshTimestamp($timestamp) || $signature === false) {
            return null;
        }
        $key = @openssl_pkey_get_public(file_get_contents($keyPath));
        if (! $key || openssl_verify($client.'|'.$timestamp, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            return null;
        }
        $token = Str::random(64);
        Cache::put('bri:callback-token:'.hash('sha256', $token), $client, (int) config('bri.callback_token_ttl', 900));

        return $token;
    }

    public function verifyCallback(Request $request): bool
    {
        $secret = config('bri.callback_client_secret');
        $partner = config('bri.callback_partner_id');
        $client = config('bri.callback_client_id');
        $token = $request->bearerToken();
        $timestamp = $request->header('X-TIMESTAMP');
        if (! is_string($secret) || $secret === '' || ! is_string($partner) || $partner === '' || ! is_string($client) || $client === ''
            || ! is_string($token) || $token === '' || ! $this->freshTimestamp($timestamp)
            || $request->header('X-PARTNER-ID') !== $partner
            || ($request->hasHeader('CHANNEL-ID') && ! preg_match('/^\d{5}$/D', $request->header('CHANNEL-ID', '')))
            || (! str_ends_with($request->getPathInfo(), '/qr-mpm-notify') && ! $request->hasHeader('CHANNEL-ID'))
            || ! preg_match('/^[a-zA-Z0-9]{1,36}$/D', $request->header('X-EXTERNAL-ID', ''))
            || Cache::get('bri:callback-token:'.hash('sha256', $token)) !== $client) {
            return false;
        }
        try {
            // Read raw JSON: Laravel's TrimStrings middleware changes SNAP's
            // space-padded partnerServiceId and would invalidate signatures.
            $body = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($body)) {
                return false;
            }
            $expected = self::signature($request->method(), $request->getPathInfo(), $token, self::json($body), $timestamp, $secret);

            return hash_equals($expected, $request->header('X-SIGNATURE', ''));
        } catch (JsonException) {
            return false;
        }
    }
}
