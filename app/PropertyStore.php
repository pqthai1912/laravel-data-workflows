<?php

namespace App;

use Illuminate\Support\Facades\DB;

final class PropertyStore
{
    public function valid(mixed $payload): bool
    {
        return is_array($payload) && is_int($payload['id'] ?? null) && $payload['id'] > 0
            && is_int($payload['count'] ?? null) && $payload['count'] >= 0 && $payload['count'] <= 4294967295;
    }

    public function save(array $payload): void
    {
        DB::table('properties')->upsert([[
            'provider' => 'mock',
            'external_id' => $payload['id'],
            'buildings' => $payload['count'],
        ]], ['provider', 'external_id'], ['buildings']);
    }
}
