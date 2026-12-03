<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_id')->constrained();
            $table->date('occurred_on');
            $table->text('description_raw');
            $table->text('description_normalized');
            $table->bigInteger('amount_cents');
            $table->string('direction');
            $table->string('fingerprint', 64)->unique();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->string('category_source')->nullable();
            $table->decimal('confidence', 3, 2)->nullable();
            $table->text('reason')->nullable();
            $table->vector('embedding', 768)->nullable();
            $table->timestamps();
        });

        DB::statement("ALTER TABLE transactions ADD CONSTRAINT transactions_direction_check CHECK (direction IN ('in', 'out'))");
        DB::statement("ALTER TABLE transactions ADD CONSTRAINT transactions_category_source_check CHECK (category_source IN ('rule', 'llm', 'user'))");
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_confidence_check CHECK (confidence BETWEEN 0 AND 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
