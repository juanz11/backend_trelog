<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['signer_id', 'custody_session_id', 'custody_log_id', 'path', 'hash', 'mime', 'size_bytes', 'captured_at'])]
class Signature extends Model
{
    protected $appends = ['url'];

    protected function casts(): array
    {
        return [
            'captured_at' => 'datetime',
        ];
    }

    public function getUrlAttribute(): ?string
    {
        return $this->path ? url('storage/' . $this->path) : null;
    }

    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signer_id');
    }

    public function custodySession(): BelongsTo
    {
        return $this->belongsTo(CustodySession::class, 'custody_session_id');
    }

    public function custodyLog(): BelongsTo
    {
        return $this->belongsTo(CustodyLog::class, 'custody_log_id');
    }
}
