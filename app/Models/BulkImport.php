<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BulkImport extends Model
{
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_DONE = 'done';
    public const STATUS_DONE_WITH_ERRORS = 'done_with_errors';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'user_id', 'company_id', 'filename',
        'total_rows', 'created_count', 'failed_count', 'status',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class);
    }

    public function manifests(): HasMany
    {
        return $this->hasMany(Manifest::class);
    }
}
