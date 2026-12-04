<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** "out" = payable (matches money out), "in" = receivable. Existing bills were all payables: they become "out". */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            $table->string('direction')->default('out');
        });

        DB::statement("ALTER TABLE bills ADD CONSTRAINT bills_direction_check CHECK (direction IN ('in', 'out'))");
    }

    public function down(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            $table->dropColumn('direction');
        });
    }
};
