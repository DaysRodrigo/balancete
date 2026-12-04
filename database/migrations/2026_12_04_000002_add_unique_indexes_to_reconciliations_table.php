<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One transaction pays one bill and one bill is paid by one transaction. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reconciliations', function (Blueprint $table) {
            $table->unique('transaction_id');
            $table->unique('bill_id');
        });
    }

    public function down(): void
    {
        Schema::table('reconciliations', function (Blueprint $table) {
            $table->dropUnique(['transaction_id']);
            $table->dropUnique(['bill_id']);
        });
    }
};
