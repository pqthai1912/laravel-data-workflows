<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['employees', 'cycles'] as $name) {
            Schema::create($name, fn ($t) => $t->id());
        }
        DB::table('cycles')->insert(['id' => 1]);
        Schema::create('evaluations', function ($t) {
            $t->id();
            foreach (['employee', 'cycle'] as $key) {
                $t->foreignId($key.'_id')->index()->constrained();
            }
            $t->unsignedTinyInteger('score');
            $t->date('reviewed');
        });
        Schema::create('imports', function ($t) {
            $t->string('digest', 64)->primary();
        });
        Schema::create('properties', function ($t) {
            $t->string('provider', 32);
            $t->unsignedBigInteger('external_id');
            $t->unsignedInteger('buildings');
            $t->unique(['provider', 'external_id']);
        });
    }

    public function down(): void
    {
        foreach (['properties', 'imports', 'evaluations', 'employees', 'cycles'] as $n) {
            Schema::dropIfExists($n);
        }
    }
};
