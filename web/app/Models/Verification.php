<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Table(dateFormat: 'Y-m-d H:i:s.u')]
#[Hidden(['reason'])]
class Verification extends Model
{
    public const CREATED_AT = 'decided_at';
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'radius_m' => 'integer',
            'decided_at' => 'immutable_datetime',
        ];
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    public function officer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'officer_id');
    }
}