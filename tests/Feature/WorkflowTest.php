<?php

namespace Tests\Feature;

use App\Importer;
use App\RetryPolicy;
use App\Sync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function csv(string $data, bool $bom = false): array
    {
        DB::table('employees')->insertOrIgnore([['id' => 1], ['id' => 2]]);
        $path = storage_path('app/bounds.csv');
        file_put_contents($path, ($bom ? "\xEF\xBB\xBF" : '')."employee,score,date\n".$data);
        return Importer::run($path, 'all');
    }

    public function test_bom_and_inclusive_score_limits(): void
    {
        $this->assertSame(2, $this->csv("1,0,2024-02-29\n2,100,2024-02-29", true)['saved']);
        $this->assertDatabaseHas('evaluations', ['employee_id'=>1,'score'=>0]);
        $this->assertDatabaseHas('evaluations', ['employee_id'=>2,'score'=>100]);
    }

    public function test_column_count_and_invalid_calendar_dates(): void
    {
        foreach (['1,55','1,55,2024-02-29,extra','1,45,2025-02-29','1,45,2026-02-30'] as $row) {
            $this->assertSame([1], $this->csv($row)['errors']);
        }
        $this->assertDatabaseCount('evaluations',0);
    }

    public function test_failure_after_first_write_rolls_back_the_entire_file(): void
    {
        $path=storage_path('app/db_failure.csv');
        Importer::generate($path,500);
        file_put_contents($path,"501,10,2026-02-28\n",FILE_APPEND);
        $result=Importer::run($path,'all',500);
        $this->assertSame([501],$result['errors']);
        $this->assertDatabaseCount('evaluations',0);
        $this->assertDatabaseCount('imports',0);
    }

    public function test_alternate_batch_sizes_and_duplicate_across_batches(): void
    {
        foreach ([500,2000] as $size) {
            $path=storage_path('app/duplicate.csv');
            Importer::generate($path,$size);
            file_put_contents($path,"1,10,2026-02-28\n",FILE_APPEND);
            $result=Importer::run($path,'batch',$size);
            $this->assertSame([$size+1],$result['errors']);
            $this->assertSame($size,$result['saved']);
            DB::table('evaluations')->delete();
        }
    }

    public function test_retry_after_and_exponential_floor(): void
    {
        $policy=new RetryPolicy();
        $this->assertSame(50,$policy->delay(0,'',0));
        $this->assertSame(100,$policy->delay(1,'invalid',0));
        $this->assertSame(200,$policy->delay(2,'0',0));
        $this->assertSame(2000,$policy->delay(0,'2',0));
        $this->assertSame(1000,$policy->delay(0,'Thu, 01 Jan 1970 00:00:01 GMT',0));
        $this->assertSame(3000,$policy->delay(0,'999999999999999999999',0));
    }

    public function test_injected_sleeper_records_delays_and_stops_after_success(): void
    {
        Http::fakeSequence()->pushStatus(503)->push([],429,['Retry-After'=>'1'])->push(['id'=>1,'count'=>0]);
        $delays=[];
        $result=Sync::run('recover',function(int $ms) use (&$delays){$delays[]=$ms;});
        $this->assertSame([50,1000],$delays);
        $this->assertTrue($result['ok']);
        $this->assertDatabaseCount('properties',1);
    }

    public function test_invalid_success_payload_is_not_retried(): void
    {
        Http::fakeSequence()->push(['id'=>1,'count'=>-1])->push(['id'=>0,'count'=>3])->push(['id'=>1,'count'=>'4']);
        for ($i=0;$i<3;$i++) {
            $this->assertSame('invalid_payload',Sync::run('invalid')['reason']);
        }
        Http::assertSentCount(3);
        $this->assertDatabaseCount('properties',0);
    }

    public function test_two_concurrent_upserts_share_one_key(): void
    {
        $db = DB::connection()->getConfig();
        $this->assertSame('workflow55_test',$db['database']);
        $this->assertSame('127.0.0.1',$db['host']);
        $connect = fn()=>new \mysqli('127.0.0.1',$db['username'],$db['password'],'workflow55_test',(int)$db['port']);
        $a=$connect();
        $b=$connect();
        $key=bin2hex(random_bytes(8));
        $sql="INSERT INTO properties(provider,external_id,buildings) VALUES ('$key',1,7) ON DUPLICATE KEY UPDATE buildings=7";
        try {
            $a->begin_transaction();
            $a->query($sql);
            $b->query($sql, MYSQLI_ASYNC);
            $a->commit();
            $this->assertTrue($b->reap_async_query());
            $this->assertSame(1,(int)$a->query("SELECT count(*) FROM properties WHERE provider='$key' AND external_id=1")->fetch_row()[0]);
        } finally {
            $a->rollback();
            $b->close();
            $a->query("DELETE FROM properties WHERE provider='$key'");
            $a->close();
        }
    }

    public function test_timeout_and_connection_are_distinct(): void
    {
        Http::fake(['*'=>Http::failedConnection('cURL error 28: Operation timed out')]);
        $this->assertSame(array_fill(0,4,'timeout'),Sync::run('exhaust')['statuses']);
    }
}
