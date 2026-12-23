<?php

namespace Tests\Feature;

use App\Importer;
use App\Sync;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DataTest extends TestCase
{
    use DatabaseMigrations;

    public function test_csv(): void
    {
        $file = storage_path('app/test.csv');
        foreach (['all' => 0, 'batch' => 1001] as $mode => $saved) {
            DB::table('evaluations')->delete();
            DB::table('imports')->delete();
            Importer::generate($file, 2001, 1002);
            $this->assertSame([1002], Importer::run($file, $mode)['errors']);
            DB::purge();
            $this->assertDatabaseCount('evaluations', $saved);
            Importer::generate($file, 2001);
            $this->assertSame(2001 - $saved, Importer::run($file, $mode)['saved']);
            $this->assertSame(0, Importer::run($file, $mode)['saved']);
            $this->assertDatabaseCount('evaluations', 2001);
        }
    }

    public function test_invalid(): void
    {
        $file = storage_path('app/test.csv');
        foreach (['', 'a', '101', '-1', "\xFF", '999999999999999999999'] as $score) {
            file_put_contents($file, "employee,score,date\n1,$score,2026-01-01\n");
            $this->assertSame([1], Importer::run($file, 'all')['errors']);
        }
        foreach ([1, 1001] as $n) {
            Importer::generate($file, $n);
            file_put_contents($file, "1,1,2026-01-01\n", FILE_APPEND);
            $this->assertSame([$n + 1], Importer::run($file, 'all')['errors']);
        }
        $this->assertDatabaseCount('evaluations', 0);
    }

    public function test_sync(): void
    {
        Http::preventStrayRequests();
        Http::fakeSequence()->pushStatus(503)->pushStatus(429)->push(['id' => 1, 'count' => 7])->push(['id' => 1, 'count' => 7])->pushStatus(400)->push(['bad' => 1]);
        $this->assertSame([503, 429, 200], Sync::run('recover')['statuses']);
        $this->assertTrue(Sync::run('first')['ok']);
        $this->assertDatabaseCount('properties', 1);
        $this->assertSame([400], Sync::run('bad')['statuses']);
        $this->assertFalse(Sync::run('invalid')['ok']);
        Http::assertSentCount(6);
    }

    public function test_limit(): void
    {
        Http::fake(['*' => Http::response([], 503)]);
        $this->assertFalse(Sync::run('exhaust')['ok']);
        Http::assertSentCount(4);
        $this->assertDatabaseCount('properties', 0);
    }

    public function test_indexes(): void
    {
        $migration = require database_path('migrations/2026_01_01_000002_unique.php');
        $migration->down();
        $this->assertFalse(Schema::hasIndex('evaluations', 'uq_employee_cycle'));
        $this->assertCount(2, Schema::getForeignKeys('evaluations'));
        $migration->up();
        $this->assertTrue(Schema::hasIndex('evaluations', 'uq_employee_cycle'));
    }

    public function test_connection_failure(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        $this->assertSame(array_fill(0, 4, 'connection'), Sync::run('exhaust')['statuses']);
    }

    public function test_constraint(): void
    {
        $file = storage_path('app/fk.csv');
        file_put_contents($file, "employee,score,date\n99,70,2026-01-01\n");
        $this->assertSame([1], Importer::run($file, 'all')['errors']);
        $this->assertDatabaseCount('evaluations', 0);
        $migration = require database_path('migrations/2026_01_01_000002_unique.php');
        $migration->down();
        DB::table('employees')->insert(['id' => 1]);
        $row = ['cycle_id' => 1, 'employee_id' => 1, 'score' => 80, 'reviewed' => '2026-01-01'];
        DB::table('evaluations')->insert([$row, $row]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('1 duplicate groups');
        try {
            $migration->up();
        } finally {
            $this->assertDatabaseCount('evaluations', 2);
            DB::table('evaluations')->delete();
            $migration->up();
        }
    }
}
