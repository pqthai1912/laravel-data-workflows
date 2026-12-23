<?php
// Run only in the disposable lab. All fixtures use a unique table name.
use Illuminate\Support\Facades\DB;
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$config = DB::connection()->getConfig();
if (!$app->environment('local') || $config['host']!=='127.0.0.1' || $config['database']!=='workflow55' || !empty($config['unix_socket'])) {
    throw new RuntimeException('Expected a disposable lab');
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$connect = fn()=>new mysqli('127.0.0.1',$config['username'],$config['password'],'workflow55',(int)$config['port']);
$a=$connect();
$b=$connect();
$table='stock_'.bin2hex(random_bytes(5));
$a->query("CREATE TABLE $table(id INT PRIMARY KEY, qty INT NOT NULL) ENGINE=InnoDB");
try {
    $report=['mysql'=>$a->server_info,'connections'=>[$a->thread_id,$b->thread_id],'utc'=>gmdate('c')];
    $take=fn($id)=>"UPDATE $table SET qty=qty-1 WHERE id=$id";
    $balance=fn()=>array_map('intval',array_column($a->query("SELECT qty FROM $table ORDER BY id")->fetch_all(),0));
    foreach(['deadlock','ordered','timeout'] as $mode){
        $a->query("DELETE FROM $table");
        $a->query("INSERT INTO $table VALUES (5,20),(7,20)");
        foreach([$a,$b] as $conn){
            $conn->query('SET innodb_lock_wait_timeout='.($mode==='timeout'?1:5));
            $conn->begin_transaction();
        }
        $errors=[];
        $start=hrtime(true);
        $a->query($take(7));
        if ($mode==='deadlock'){
            $b->query($take(5));
            $a->query($take(5), MYSQLI_ASYNC);
            try {
                $b->query($take(7));
                $b->commit();
            } catch (mysqli_sql_exception $e){
                $errors['B']=$e->getCode();
                $b->rollback();
            }
            try {
                $a->reap_async_query();
                $a->commit();
            } catch (mysqli_sql_exception $e){
                $errors['A']=$e->getCode();
                $a->rollback();
            }
        } elseif($mode==='ordered'){
            $b->query($take(7), MYSQLI_ASYNC);
            $a->query($take(5));
            $a->commit();
            $b->reap_async_query();
            $b->query($take(5));
            $b->commit();
        } else {
            try {
                $b->query($take(7));
            } catch (mysqli_sql_exception $e) {
                $errors['B']=$e->getCode();
                $b->rollback();
            }
            $a->query($take(5));
            $a->commit();
        }
        $ms=round((hrtime(true)-$start)/1e6,2);
        $beforeRetry=$balance();
        if ($errors){
            $retry=isset($errors['A'])?$a:$b;
            $retry->begin_transaction();
            $retry->query($take(7));
            $retry->query($take(5));
            $retry->commit();
        }
        $after=$balance();
        $expected=['deadlock'=>[1213],'ordered'=>[],'timeout'=>[1205]];
        if (array_values($errors)!==$expected[$mode] || $after!==[18,18] || $beforeRetry!==($errors?[19,19]:[18,18])) {
            throw new RuntimeException("Unexpected result: $mode");
        }
        $report[$mode]=compact('ms','errors','beforeRetry','after');
    }
    echo json_encode($report,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
} finally {
    $a->close();
    $b->close();
    DB::statement("DROP TABLE $table");
}
