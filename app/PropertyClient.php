<?php

namespace App;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class PropertyClient
{
    public function fetch(string $scenario, int $attempt): array
    {
        try {
            $response = Http::timeout(1)->withoutRedirecting()->get(config('services.property.url'), [
                'case' => $scenario,
                'attempt' => $attempt,
            ]);

            return [$response->status(), $response->json(), $response->header('Retry-After') ?? ''];
        } catch (ConnectionException $e) {
            $timeout = preg_match('/cURL error 28\b|timed out/i', $e->getMessage());

            return [$timeout ? 'timeout' : 'connection', null, ''];
        }
    }
}
