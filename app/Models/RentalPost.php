<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RentalPost extends Model
{
    public const AWAITING_REVIEW = 'review';

    public const CONFIRMED_VIOLATION = 'violation';

    protected $table = 'rental_posts';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'expired_at' => 'datetime',
            'moderation_hidden_at' => 'datetime',
            'publication_cycle' => 'integer',
        ];
    }

    public function scopeVisibleNow(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('status', 'published')
            ->where(fn ($q) => $q->whereNull('published_at')->orWhere('published_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('expired_at')->orWhere('expired_at', '>', now()));
    }
    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function images(): HasMany
    {
        return $this->hasMany(RentalPostImage::class)
            ->orderBy('sort_order');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(PostReport::class);
    }

    public function openReports(): HasMany
    {
        return $this->reports()->whereIn('status', PostReport::OPEN_STATUSES);
    }

    public function moderationActions(): array
    {
        return match (true) {
            $this->status === 'pending' => ['published' => 'Duyệt đăng', 'rejected' => 'Từ chối'],
            $this->status === 'published' => ['hidden' => 'Ẩn tin'],
            $this->status === 'hidden' && $this->moderation_state === self::AWAITING_REVIEW => [
                'restore' => 'Khôi phục', 'violation' => 'Xác nhận vi phạm',
            ],
            default => [],
        };
    }
}
