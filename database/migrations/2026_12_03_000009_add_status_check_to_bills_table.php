<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE bills ALTER COLUMN status SET DEFAULT 'open'");
        DB::statement("ALTER TABLE bills ADD CONSTRAINT bills_status_check CHECK (status IN ('open', 'paid'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE bills DROP CONSTRAINT bills_status_check');
        DB::statement('ALTER TABLE bills ALTER COLUMN status DROP DEFAULT');
    }
};
