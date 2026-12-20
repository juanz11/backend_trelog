<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

#[Fillable(['custody_session_id', 'item_type', 'action', 'driver_id', 'station_id', 'compartment_id', 'route_id', 'recorded_at', 'signature_hash', 'manual_release', 'authorized_by'])]
class CustodyLog extends Model
{
    public const ACTION_REMOVED = 'removed';
    public const ACTION_RETURNED = 'returned';

    public const ITEM_VEHICLE_KEY = 'vehicle_key';
    public const ITEM_MAILBOX_KEY = 'mailbox_key';
    public const ITEM_FUEL_CARD = 'fuel_card';
    public const ITEM_ACCESS_CARD = 'access_card';
    public const ITEM_SCANNER = 'scanner';
    public const ITEM_PACKAGES = 'packages';
    public const ITEM_DOCUMENTS = 'documents';
    public const ITEM_PHONE = 'phone';

    public const ITEM_TYPES = [
        self::ITEM_VEHICLE_KEY,
        self::ITEM_MAILBOX_KEY,
        self::ITEM_FUEL_CARD,
        self::ITEM_ACCESS_CARD,
        self::ITEM_SCANNER,
        self::ITEM_PACKAGES,
        self::ITEM_DOCUMENTS,
        self::ITEM_PHONE,
    ];

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'recorded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CustodyLog $log) {
            $log->previous_hash = static::query()->latest('id')->value('entry_hash');
            $log->entry_hash = $log->computeEntryHash();
        });

        static::updating(fn () => throw new LogicException('Custody logs are immutable.'));
        static::deleting(fn () => throw new LogicException('Custody logs are immutable.'));
    }

    public function computeEntryHash(): string
    {
        return hash('sha256', json_encode([
            'custody_session_id' => $this->custody_session_id,
            'item_type' => $this->item_type,
            'action' => $this->action,
            'driver_id' => $this->driver_id,
            'station_id' => $this->station_id,
            'compartment_id' => $this->compartment_id,
            'route_id' => $this->route_id,
            'recorded_at' => optional($this->recorded_at)->toIso8601String(),
            'signature_hash' => $this->signature_hash,
            'previous_hash' => $this->previous_hash,
        ]));
    }

    public function hasValidHash(): bool
    {
        return hash_equals($this->computeEntryHash(), (string) $this->entry_hash);
    }

    public function authorizedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(CustodySession::class, 'custody_session_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }

    public function compartment(): BelongsTo
    {
        return $this->belongsTo(Compartment::class);
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(DeliveryRoute::class, 'route_id');
    }
}
