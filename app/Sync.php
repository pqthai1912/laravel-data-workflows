<?php

namespace App;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class Sync
{
    public static function run(string $scenario, ?callable $sleep = null): array
    {
        $client = new PropertyClient();
        $policy = new RetryPolicy();
        $store = new PropertyStore();
        $statuses = $delays = [];
        $ok = false;
        $reason = 'exhausted';

        for ($attempt = 0; $attempt <= RetryPolicy::MAX_RETRIES; ++$attempt) {
            [$status, $payload, $header] = $client->fetch($scenario, $attempt);
            $statuses[] = $status;
            if (is_int($status) && $status >= 200 && $status < 300) {
                $ok = $store->valid($payload);
                $reason = $ok ? 'upsert' : 'invalid_payload';
                if ($ok) {
                    $store->save($payload);
                }
                break;
            }
            if (!$policy->transient($status)) {
                $reason = 'http_'.$status;
                break;
            }
            if ($attempt < RetryPolicy::MAX_RETRIES) {
                $delay = $policy->delay($attempt, $header, time());
                $delays[] = $delay;
                Log::info('Retry scheduled', compact('attempt', 'status', 'delay'));
                if ($sleep) {
                    $sleep($delay);
                } elseif (!app()->runningUnitTests()) {
                    usleep($delay * 1000);
                }
            }
        }
        if (!$ok) {
            Log::warning('Sync stopped', compact('statuses', 'reason'));
        }

        return compact('statuses', 'delays', 'reason', 'ok') + ['properties' => DB::table('properties')->count()];
    }
}
