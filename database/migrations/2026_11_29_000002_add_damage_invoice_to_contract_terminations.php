<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contract_terminations', function (Blueprint $table) {
            $table->decimal('damage_amount', 15, 2)->default(0);
            $table->text('damage_description')->nullable();
            $table->foreignId('damage_invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('contract_terminations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('damage_invoice_id');
            $table->dropColumn(['damage_amount', 'damage_description']);
        });
    }
};
