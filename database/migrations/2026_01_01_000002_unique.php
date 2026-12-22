<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $keys = ['employee_id', 'cycle_id'];
        $duplicates = DB::table('evaluations')->select($keys)->groupBy($keys)->havingRaw('COUNT(*) > 1')->get()->count();
        if ($duplicates) {
            throw new RuntimeException("$duplicates duplicate groups");
        }
        Schema::table('evaluations', fn ($t) => $t->unique($keys, 'uq_employee_cycle'));
    }

    public function down(): void
    {
        Schema::table('evaluations', fn ($t) => $t->dropUnique('uq_employee_cycle'));
    }
};
