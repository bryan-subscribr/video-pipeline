<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VeoAccount extends Model
{
    protected $fillable = [
        'label',
        'session_token',
        'bearer_token',
        'bearer_expires_at',
        'project_id',
        'is_active',
        'last_error',
        'last_error_at',
        'total_clips_submitted',
        'last_used_at',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'bearer_expires_at' => 'datetime',
            'last_error_at' => 'datetime',
            'last_used_at' => 'datetime',
            'total_clips_submitted' => 'integer',
        ];
    }

    public function hasFreshBearerToken(): bool
    {
        return $this->bearer_token !== null
            && $this->bearer_expires_at !== null
            && $this->bearer_expires_at->isFuture();
    }

    public function markError(string $error): void
    {
        $this->update([
            'last_error' => $error,
            'last_error_at' => now(),
            'is_active' => false,
        ]);
    }

    public function markHealthy(): void
    {
        $this->update([
            'last_error' => null,
            'last_error_at' => null,
            'is_active' => true,
        ]);
    }

    /**
     * Scope to active accounts ordered by least recently used (for fair rotation).
     */
    public function scopeActive($query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('is_active', true)->orderBy('last_used_at');
    }
}
