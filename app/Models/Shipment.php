<?php

namespace App\Models;

use App\Helpers\TrackingGenerator;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'user_id',
    'company_id',
    'contract_id',
    'bulk_import_id',
    'driver_id',
    'assigned_at',
    'tracking_number',
    'origin',
    'destination',
    'recipient_name',
    'recipient_email',
    'recipient_phone',
    'recipient_company',
    'recipient_address',
    'recipient_city',
    'recipient_country',
    'recipient_zip',
    'sender_name',
    'sender_company',
    'sender_address',
    'sender_city',
    'sender_country',
    'sender_zip',
    'sender_phone',
    'sender_email',
    'service_type',
    'delivery_mode',
    'pickup_date',
    'pickup_window',
    'weight',
    'dimensions',
    'pieces',
    'packages',
    'status',
    'status_history',
    'notes',
    'payment_method',
    'payment_method_id',
    'payment_status',
    'payment_intent_id',
    'payment_charge_id',
    'paid_at',
    'payment_bank',
    'payment_reference',
    'charge_to_account',
    'invoice_number',
    'amount',
    'distance_km',
    'prohibited_declared_at',
    'prohibited_list_version',
    'prohibited_ip',
    'invoiced_at',
    'cancelled_at',
    'delivered_at',
    'cancel_fee',
    'cancel_fee_percent',
    'return_reviewed_at',
    'return_reviewed_by',
    'return_processed_at',
    'return_processed_by',
])]
class Shipment extends Model
{
    protected function casts(): array
    {
        return [
            'packages' => 'array',
            'status_history' => 'array',
            'assigned_at' => 'datetime',
            'pickup_date' => 'date',
            'invoiced_at' => 'datetime',
            'paid_at' => 'datetime',
            'payment_reviewed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'delivered_at' => 'datetime',
            'return_reviewed_at' => 'datetime',
            'return_processed_at' => 'datetime',
            'cancel_fee' => 'decimal:2',
            'cancel_fee_percent' => 'decimal:2',
            'amount' => 'decimal:2',
            'distance_km' => 'decimal:2',
            'prohibited_declared_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function paymentReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payment_reviewed_by');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function bulkImport(): BelongsTo
    {
        return $this->belongsTo(BulkImport::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function returnReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'return_reviewed_by');
    }

    public function returnProcessor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'return_processed_by');
    }

    public function stop(): HasOne
    {
        return $this->hasOne(RouteStop::class, 'shipment_id');
    }

    public function manifestDetail(): HasOne
    {
        return $this->hasOne(ManifestDetail::class, 'shipment_id');
    }

    public function requests(): HasMany
    {
        return $this->hasMany(ShipmentRequest::class);
    }

    public function packageItems(): HasMany
    {
        return $this->hasMany(ShipmentPackage::class);
    }

    public function legalAcceptances(): HasMany
    {
        return $this->hasMany(LegalAcceptance::class);
    }

    /**
     * Boot the model and auto-generate tracking number if not set
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($shipment) {
            if (empty($shipment->tracking_number)) {
                $shipment->tracking_number = self::generateTrackingNumber($shipment);
            }
        });
    }

    /**
     * Generate tracking number for this shipment
     *
     * @param self $shipment
     * @return string
     */
    protected static function generateTrackingNumber(self $shipment): string
    {
        return TrackingGenerator::generateFromRoute(
            $shipment->origin ?? '',
            $shipment->destination ?? '',
            $shipment->service_type ?? ''
        );
    }

    /**
     * Parse the tracking number and return its components
     *
     * @return array|null
     */
    public function getParsedTracking(): ?array
    {
        return $this->tracking_number ? TrackingGenerator::parse($this->tracking_number) : null;
    }

    /**
     * Get tracking URL for QR code
     *
     * @param string|null $baseUrl
     * @return string
     */
    public function getTrackingUrl(?string $baseUrl = null): string
    {
        if (!$this->tracking_number) {
            return '';
        }
        return TrackingGenerator::getTrackingUrl(
            $this->tracking_number,
            $baseUrl ?? config('app.tracking_url', 'https://track.tr3slog.com')
        );
    }
}
