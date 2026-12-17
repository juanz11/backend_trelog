<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['compartment_id', 'driver_id', 'route_id', 'item_type', 'state'])]
class CustodySession extends Model
{
    public const STATE_SEALED = 'sealed';
    public const STATE_OPEN = 'open';
    public const STATE_IN_POSSESSION = 'in_possession';
    public const STATE_RETURN_OPEN = 'return_open';
    public const STATE_RETURNED = 'returned';

    public const STATES = [
        self::STATE_SEALED,
        self::STATE_OPEN,
        self::STATE_IN_POSSESSION,
        self::STATE_RETURN_OPEN,
        self::STATE_RETURNED,
    ];

    protected function casts(): array
    {
        return [
            'door_opened_at' => 'datetime',
            'last_event_at' => 'datetime',
            'returned_at' => 'datetime',
        ];
    }

    /** Sesiones no terminadas (el ítem aún está bajo custodia del ciclo). */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->where('state', '!=', self::STATE_RETURNED);
    }

    public function compartment(): BelongsTo
    {
        return $this->belongsTo(Compartment::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(DeliveryRoute::class, 'route_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(CustodyLog::class, 'custody_session_id');
    }
}
