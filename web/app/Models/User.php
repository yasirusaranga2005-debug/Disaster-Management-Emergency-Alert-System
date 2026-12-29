<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

// Assign role_id and active through trusted application logic.
#[Fillable(['name', 'email', 'phone', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements \Illuminate\Contracts\Auth\MustVerifyEmail
{
    use HasFactory, Notifiable;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'active' => 'boolean',
        ];
    }

    // Each user has one role through users.role_id.
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }
    
    public function reportedIncidents(): HasMany
    {
    return $this->hasMany(Incident::class, 'reporter_id');
    }

    public function recordedStatusEvents(): HasMany
    {
    return $this->hasMany(StatusEvent::class, 'actor_id');
    }
    public function verificationDecisions(): HasMany
    {
        return $this->hasMany(
            Verification::class,
            'officer_id'
        );
    }

    public function isReviewOfficer(): bool
    {
        return $this->exists && static::query()
            ->whereKey($this->getKey())
            ->where('active', true)
            ->whereNotNull('email_verified_at')
            ->whereHas('role', fn ($q) =>
                $q->where('code', 'officer')
            )
            ->exists();
    }
}
