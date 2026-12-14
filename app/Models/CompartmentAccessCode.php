<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['compartment_id', 'driver_id', 'code_hash', 'qr_hash', 'expires_at', 'used_at', 'revoked_at', 'created_by'])]
#[Hidden(['code_hash', 'qr_hash'])]
class CompartmentAccessCode extends Model
{
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function compartment(): BelongsTo
    {
        return $this->belongsTo(Compartment::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Códigos emitidos que aún pueden consumirse o revocarse. */
    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->whereNull('used_at')->whereNull('revoked_at');
    }

    public function isUsable(): bool
    {
        return is_null($this->used_at)
            && is_null($this->revoked_at)
            && $this->expires_at?->isFuture();
    }
}
