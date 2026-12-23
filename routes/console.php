<?php

use App\Importer;
use App\Sync;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

Artisan::command('lab:import {rows=60000} {bad=0} {policy=all} {--fresh}', function () {
    if (! in_array(DB::connection()->getDatabaseName(), ['workflow55','workflow56_video'], true) || config('database.connections.mysql.host') !== '127.0.0.1' || ! app()->environment('local')) {
        throw new RuntimeException('Use the disposable local workflow55 or workflow56_video schema');
    }
    if ($this->option('fresh')) {
        DB::table('evaluations')->truncate();
        DB::table('imports')->truncate();
    }
    $file = storage_path('app/sample.csv');
    $n = (int) $this->argument('rows');
    Importer::generate($file, $n, (int) $this->argument('bad'));
    memory_reset_peak_usage();
    $start = hrtime(true);
    $result = Importer::run($file, $this->argument('policy'));
    $ms = (hrtime(true) - $start) / 1e6;
    $peak = memory_get_peak_usage(true) / 1048576;
    $count = DB::table('evaluations')->count();
    $this->line(json_encode($result + compact('ms', 'peak', 'count') + ['rows' => $n, 'rowsPerSec' => round($result['saved'] * 1000 / $ms)]));
});
Artisan::command('lab:sync {case}', function () {
    $this->line(json_encode(Sync::run($this->argument('case'))));
});
