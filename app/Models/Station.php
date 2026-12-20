<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['external_id', 'code', 'name', 'type', 'hub', 'active', 'last_seen_at'])]
class Station extends Model
{
    public const TYPE_KEY = 'key';
    public const TYPE_MAILBOX = 'mailbox';

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'last_seen_at' => 'datetime',
        ];
    }

    public function compartments(): HasMany
    {
        return $this->hasMany(Compartment::class);
    }
}
