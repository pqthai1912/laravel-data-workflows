<?php

namespace App;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class Sync
{
    public static function run(string $scenario): array
    {
        $statuses = [];
        $ok = false;
        for ($i = 0; $i < 4; $i++) {
            $wait = 50 * (2 ** $i);
            try {
                $response = Http::timeout(1)->withQueryParameters(['case' => $scenario, 'attempt' => $i])->get('http://127.0.0.1:33556/');
                $status = $response->status();
                $statuses[] = $status;
                if ($response->successful()) {
                    $id = $response->json('id');
                    $count = $response->json('count');
                    if (is_int($id) && $id > 0 && is_int($count) && $count >= 0 && $count <= 4294967295) {
                        DB::table('properties')->upsert([['provider' => 'mock', 'external_id' => $id, 'buildings' => $count]], ['provider', 'external_id'], ['buildings']);
                        $ok = true;
                    }
                    break;
                }
                if (! in_array($status, [429, 503], true)) {
                    break;
                }
                $after = $response->header('Retry-After');
                if ($after !== '') {
                    $wait = min(3000, max($wait, 1000 * (is_numeric($after) ? (int) $after : strtotime($after) - time())));
                }
            } catch (ConnectionException) {
                $statuses[] = 'timeout';
            }
            if ($i < 3 && ! app()->runningUnitTests()) {
                usleep($wait * 1000);
            }
        }
        if (! $ok) {
            Log::warning('Sync stopped', compact('statuses'));
        }

        return compact('statuses', 'ok') + ['properties' => DB::table('properties')->count()];
    }
}
