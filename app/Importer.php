<?php

namespace App;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class Importer
{
    public static function generate(string $file, int $rows, int $bad = 0): void
    {
        $fp = fopen($file, 'wb');
        fwrite($fp, "employee,score,date\n");
        for ($i = 1; $i <= $rows; $i++) {
            fwrite($fp, $i.','.($i % 101).','.($i === $bad ? '2026-02-30' : '2026-02-28')."\n");
        }
        fclose($fp);
        for ($start = DB::table('employees')->max('id') + 1; $start <= $rows; $start += 1000) {
            DB::table('employees')->insert(array_map(fn ($id) => ['id' => $id], range($start, min($start + 999, $rows))));
        }
    }

    public static function run(string $file, string $policy, int $size = 1000): array
    {
        if (! in_array($size, [500, 1000, 2000], true) || ! in_array($policy, ['batch', 'all'], true)) {
            throw new RuntimeException('Invalid policy');
        }
        $phases = array_fill_keys(['hash','read','validate','lookup','write','commit'], 0);
        $tick = hrtime(true);
        $mark = static function (string $stage) use (&$tick, &$phases) {
            $now = hrtime(true);
            $phases[$stage] += ($now - $tick) / 1e6;
            $tick = $now;
        };
        $digest = hash_file('sha256', $file);
        $mark('hash');
        $saved = 0;
        $errors = [];
        if (DB::table('imports')->where('digest', $digest)->exists()) {
            return compact('saved', 'errors');
        }
        $fp = fopen($file, 'rb');
        $row = 0;
        $seen = [];
        $uuid = bin2hex(random_bytes(6));
        try {
            if (preg_replace('/^\xEF\xBB\xBF/', '', trim(fgets($fp))) !== 'employee,score,date') {
                throw new RuntimeException('Invalid columns');
            }
            $atomic = $policy === 'all';
            if ($atomic) {
                DB::beginTransaction();
            }
            while (! feof($fp)) {
                $batch = [];
                $invalid = false;
                for ($j = 0; $j < $size && ($fields = fgetcsv($fp, 0, ',', '"', '')) !== false; $j++) {
                    $mark('read');
                    $row++;
                    [$id,$score,$date] = array_pad($fields, 3, '');
                    if (count($fields) !== 3 || ! preg_match('/^[1-9][0-9]{0,8}$/D', $id ?? '') || isset($seen[$id]) || ! preg_match('/^[0-9]{1,3}$/D', $score) || $score > 100 || ! preg_match('/^([1-9]\d{3})-(\d\d)-(\d\d)$/D', $date, $d) || ! checkdate($d[2], $d[3], $d[1])) {
                        $errors[] = $row;
                        $invalid = true;
                        $mark('validate');

                        continue;
                    }
                    $seen[$id] = true;
                    $batch[] = ['employee_id' => (int) $id, 'cycle_id' => 1, 'score' => (int) $score, 'reviewed' => $date];
                    $mark('validate');
                }
                if (! $batch && ! $invalid) {
                    break;
                }
                if (! $atomic) {
                    DB::beginTransaction();
                }
                try {
                    if ($invalid) {
                        throw new RuntimeException('Invalid row');
                    }
                    $existing = DB::table('evaluations')->where('cycle_id', 1)->whereIn('employee_id', array_column($batch, 'employee_id'))->pluck('employee_id')->all();
                    $mark('lookup');
                    if ($existing) {
                        $skip = array_flip($existing);
                        $batch = array_values(array_filter($batch, fn ($r) => ! isset($skip[$r['employee_id']])));
                    }
                    if ($batch) {
                        DB::table('evaluations')->insert($batch);
                    }
                    $mark('write');
                    if (! $atomic) {
                        DB::commit();
                        $mark('commit');
                    }
                    $saved += count($batch);
                } catch (\Throwable $e) {
                    DB::rollBack();
                    if (! $invalid) {
                        $errors[] = $row;
                    }
                    Log::warning('Import failed', ['run' => $uuid, 'batch' => ceil($row / $size), 'row' => end($errors), 'code' => $e->getCode()]);
                    if ($atomic) {
                        $saved = 0;
                        break;
                    }
                }
            }
            if (! $errors) {
                DB::table('imports')->insert(['digest' => $digest]);
            }
            if ($atomic && ! $errors) {
                $mark('write');
                DB::commit();
                $mark('commit');
            }

            return compact('saved', 'errors', 'phases', 'digest');
        } catch (\Throwable $e) {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }throw $e;
        } finally {
            fclose($fp);
        }
    }
}
