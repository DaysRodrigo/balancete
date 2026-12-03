<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reconciliations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_id')->constrained();
            $table->foreignId('bill_id')->constrained();
            $table->string('method');
            $table->decimal('score', 3, 2);
            $table->timestamps();
        });

        DB::statement("ALTER TABLE reconciliations ADD CONSTRAINT reconciliations_method_check CHECK (method IN ('exact', 'approximate', 'manual'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliations');
    }
};
