<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE imports ALTER COLUMN status SET DEFAULT 'pending'");
        DB::statement("ALTER TABLE imports ADD CONSTRAINT imports_status_check CHECK (status IN ('pending', 'processing', 'done', 'failed'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE imports DROP CONSTRAINT imports_status_check');
        DB::statement('ALTER TABLE imports ALTER COLUMN status DROP DEFAULT');
    }
};
