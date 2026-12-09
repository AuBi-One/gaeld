<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An employee's own value for one line of the rate set ("barème"), for a period: a rate in %
 * or a fixed monthly amount in CHF (e.g. the LPP contribution the pension fund states for this
 * person). The set still gives the line's name, account and certificate box; only the value
 * is personal. Periods of one employee and line never overlap; no end date = still valid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_deduction_rates', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('employee_id')->constrained()->cascadeOnDelete();
            $table->string('code');
            $table->decimal('rate', 6, 4)->nullable();
            $table->decimal('amount', 10, 2)->nullable();
            $table->date('date_from');
            $table->date('date_to')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'code', 'date_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_deduction_rates');
    }
};
