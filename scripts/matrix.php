<?php
use App\Importer;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!app()->environment('local') || DB::connection()->getDatabaseName() !== 'workflow55'
    || DB::connection()->getConfig('host') !== '127.0.0.1' || !in_array('--fresh',$argv,true)) {
    throw new RuntimeException('Requires --fresh on the disposable loopback lab');
}
$file = storage_path('matrix.jsonl');
$cases = [];
foreach ([50000,60000,70000] as $rows) {
    Importer::generate(storage_path("app/$rows.csv"), $rows);
    foreach ([500,1000,2000] as $size) {
        foreach (['all','batch'] as $policy) {
            $cases[] = compact('rows','size','policy');
        }
    }
}
$hash = hash_file('sha256',app_path('Importer.php'));
$completed = [];
foreach (is_file($file) ? file($file) : [] as $line) {
    $record = json_decode($line,true,512,JSON_THROW_ON_ERROR);
    if ($record['hash'] !== $hash) throw new RuntimeException('Archive old results first');
    if ($record['valid']) $completed[$record['id']] = true;
}
mt_srand(5601);
for ($round = 1; $round <= 22; ++$round) {
    shuffle($cases);
    foreach ($cases as $case) {
        extract($case);
        $id = "$round-$rows-$size-$policy";
        if (isset($completed[$id])) continue;
        DB::table('evaluations')->truncate();
        DB::table('imports')->truncate();
        $path = storage_path("app/$rows.csv");
        memory_reset_peak_usage();
        $started = gmdate('c');
        $start = hrtime(true);
        $result = Importer::run($path,$policy,$size);
        $ms = round((hrtime(true)-$start)/1e6,3);
        $peak = memory_get_peak_usage(true)/1048576;
        $rate = round(1000*$rows/$ms);
        $check = DB::selectOne("SELECT count(*) n,count(distinct employee_id) ids,sum(score<>mod(employee_id,101) OR reviewed<>'2026-02-28' OR cycle_id<>1 OR employee_id NOT BETWEEN 1 AND $rows) bad FROM evaluations");
        $valid = $check->n == $rows && $check->ids == $rows && !$check->bad && $result['saved']===$rows && !$result['errors'];
        $warmup = $round <= 2;
        $result['phases'] = array_map(fn($n)=>round($n,3),$result['phases']);
        $data = $case + $result + compact('hash','started','id','round','warmup','ms','peak','rate','check','valid');
        file_put_contents($file,json_encode($data,JSON_THROW_ON_ERROR)."\n",FILE_APPEND|LOCK_EX);
        echo "$id $ms ms\n";
        if (!$valid) throw new RuntimeException("Verification failed for $id");
    }
}
