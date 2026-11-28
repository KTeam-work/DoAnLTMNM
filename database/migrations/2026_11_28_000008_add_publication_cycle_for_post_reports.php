<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_posts', function (Blueprint $table) {
            $table->unsignedInteger('publication_cycle')->default(0);
        });

        Schema::table('post_reports', function (Blueprint $table) {
            $table->unsignedInteger('publication_cycle')->default(0);
            $table->index(['rental_post_id', 'publication_cycle', 'status'], 'post_reports_publication_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('post_reports', function (Blueprint $table) {
            $table->dropIndex('post_reports_publication_status_idx');
            $table->dropColumn('publication_cycle');
        });

        Schema::table('rental_posts', function (Blueprint $table) {
            $table->dropColumn('publication_cycle');
        });
    }
};
