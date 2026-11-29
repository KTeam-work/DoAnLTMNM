<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('contract_terminations', 'termination_date')
            && ! Schema::hasColumn('contract_terminations', 'return_date')) {
            Schema::table('contract_terminations', function (Blueprint $table): void {
                $table->renameColumn('termination_date', 'return_date');
            });
        }
    }

    public function down(): void
    {
        // Fresh databases already have return_date from the create-table migration.
        if (Schema::hasColumns('contract_terminations', ['refund_deposit', 'return_date'])
            && ! Schema::hasColumn('contract_terminations', 'termination_date')) {
            Schema::table('contract_terminations', function (Blueprint $table): void {
                $table->renameColumn('return_date', 'termination_date');
            });
        }
    }
};
