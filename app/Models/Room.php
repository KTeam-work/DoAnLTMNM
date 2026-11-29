<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Room extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['area' => 'decimal:2', 'price' => 'decimal:2', 'deposit' => 'decimal:2'];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class);
    }

    public function activeContracts(): HasMany
    {
        return $this->contracts()->where('status', 'active');
    }

    public function currentOccupantsCount(): int
    {
        return $this->activeContracts()->withCount('members')->get()
            ->sum(fn (Contract $contract) => 1 + $contract->members_count);
    }

    public function scopeAvailableForPublicListing(Builder $query): Builder
    {
        return $query->where('status', 'available')
            ->whereDoesntHave('activeContracts');
    }

    public function isOccupied(): bool
    {
        return $this->status === 'rented'
            || ($this->active_contracts_exists ?? $this->activeContracts()->exists());
    }

    public function utilityReadings(): HasMany
    {
        return $this->hasMany(UtilityReading::class);
    }
    public function rentalPosts(): HasMany
    {
        return $this->hasMany(RentalPost::class);
    }

    public function maintenanceRequests(): HasMany
    {
        return $this->hasMany(MaintenanceRequest::class);
    }

    public function amenities(): BelongsToMany
    {
        return $this->belongsToMany(Amenity::class, 'room_amenities')
            ->withTimestamps();
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }
}
