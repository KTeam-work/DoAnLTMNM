<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_posts', function (Blueprint $table) {
            $table->string('moderation_state', 20)->nullable()->index();
            $table->text('moderation_reason')->nullable();
            $table->timestamp('moderation_hidden_at')->nullable();
        });

        DB::table('rental_posts')->where('status', 'hidden')
            ->whereExists(fn ($report) => $report->select('id')->from('post_reports')
                ->whereColumn('rental_post_id', 'rental_posts.id')
                ->where('status', 'resolved')
                ->where('action_taken', 'post_hidden')
                ->where(fn ($date) => $date->whereNull('rental_posts.published_at')
                    ->orWhereColumn('resolved_at', '>=', 'rental_posts.published_at')))
            ->update([
                'moderation_state' => 'violation',
                'moderation_reason' => 'Tin đã bị ẩn sau khi ban quản trị xác nhận báo cáo vi phạm. Vui lòng kiểm tra thông báo liên quan.',
            ]);
    }

    public function down(): void
    {
        Schema::table('rental_posts', function (Blueprint $table) {
            $table->dropIndex(['moderation_state']);
            $table->dropColumn(['moderation_state', 'moderation_reason', 'moderation_hidden_at']);
        });
    }
};
