<?php

namespace Joytekmotion\Zoho\Workdrive;

use Exception;
use Illuminate\Support\Facades\Cache;
use Joytekmotion\Zoho\Oauth\SelfClient;

class CachedSelfClient extends SelfClient
{
    private const CACHE_PREFIX = 'zoho.oauth.access-token.';

    private const LOCK_DURATION_SECONDS = 60;

    private const LOCK_WAIT_SECONDS = 10;

    private const EXPIRY_SAFETY_MARGIN_SECONDS = 60;

    public function generateAccessToken(): string
    {
        $cacheKey = $this->cacheKey();
        $token = Cache::get($cacheKey);

        if (is_string($token) && $token !== '') {
            return $token;
        }

        return Cache::lock($cacheKey . ':lock', self::LOCK_DURATION_SECONDS)
            ->block(self::LOCK_WAIT_SECONDS, function () use ($cacheKey): string {
                $token = Cache::get($cacheKey);

                if (is_string($token) && $token !== '') {
                    return $token;
                }

                return $this->refreshAccessToken($cacheKey);
            });
    }

    private function refreshAccessToken(string $cacheKey): string
    {
        if (!$this->refreshToken) {
            throw new Exception('Refresh token is required!');
        }

        $requestStartedAt = hrtime(true);
        $response = $this->makeRequest(array_merge($this->defaultBodyParams(), [
            'refresh_token' => $this->refreshToken,
            'grant_type' => 'refresh_token',
        ]));

        if (!isset($response['access_token']) || !is_string($response['access_token']) || $response['access_token'] === '') {
            throw new Exception('Access token not found in response');
        }

        $token = $response['access_token'];
        $expiresIn = filter_var($response['expires_in'] ?? null, FILTER_VALIDATE_INT);

        if ($expiresIn === false) {
            return $token;
        }

        $elapsedSeconds = (hrtime(true) - $requestStartedAt) / 1_000_000_000;
        $ttl = (int) floor($expiresIn - $elapsedSeconds - self::EXPIRY_SAFETY_MARGIN_SECONDS);

        if ($ttl > 0) {
            Cache::put($cacheKey, $token, $ttl);
        }

        return $token;
    }

    private function cacheKey(): string
    {
        return self::CACHE_PREFIX . hash('sha256', json_encode([
            $this->baseUrl,
            $this->clientId,
            $this->clientSecret,
            $this->refreshToken,
        ], JSON_THROW_ON_ERROR));
    }
}