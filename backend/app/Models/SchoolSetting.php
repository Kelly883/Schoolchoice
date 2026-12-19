<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SchoolSetting extends Model
{
    protected $fillable = [
        'school_name',
        'contact_email',
        'contact_phone',
        'address',
        'application_fee_enabled',
        'application_fee_amount',
        'logo_url',
        'brand_primary_color',
        'brand_secondary_color',
        'admission_letter_body',
        'whatsapp_number',
        'map_latitude',
        'map_longitude',
        'assignments_enabled',
        'storage_quota_mb_per_user',
        'storage_quota_mb_school',
    ];

    protected $casts = [
        'application_fee_enabled' => 'boolean',
        'application_fee_amount' => 'decimal:2',
        'map_latitude' => 'decimal:7',
        'map_longitude' => 'decimal:7',
        'assignments_enabled' => 'boolean',
        'storage_quota_mb_per_user' => 'integer',
        'storage_quota_mb_school' => 'integer',
    ];

    /** wa.me link for the configured number, or null when unset. */
    public function whatsappUrl(): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $this->whatsapp_number);

        return $digits !== '' ? 'https://wa.me/' . $digits : null;
    }

    /** Map query: precise coordinates win over the free-text address. */
    public function mapQuery(): ?string
    {
        if ($this->map_latitude !== null && $this->map_longitude !== null) {
            return $this->map_latitude . ',' . $this->map_longitude;
        }

        $address = trim((string) $this->address);

        return $address !== '' ? $address : null;
    }

    /** Keyless Google Maps embed URL, or null when nothing to map. */
    public function mapEmbedUrl(): ?string
    {
        $query = $this->mapQuery();

        return $query === null
            ? null
            : 'https://www.google.com/maps?q=' . urlencode($query) . '&output=embed';
    }

    /** "Open in Google Maps" link, or null when nothing to map. */
    public function mapLinkUrl(): ?string
    {
        $query = $this->mapQuery();

        return $query === null
            ? null
            : 'https://www.google.com/maps/search/?api=1&query=' . urlencode($query);
    }

    /** Fee is required only when enabled AND greater than zero. */
    public function applicationFeeKobo(): int
    {
        if (!$this->application_fee_enabled) {
            return 0;
        }

        return max(0, (int) round(((float) ($this->application_fee_amount ?? 0)) * 100));
    }

    /**
     * The single school profile row, created with defaults on first read so
     * consumers never have to handle a missing settings record.
     */
    public static function current(): self
    {
        return static::query()->firstOrCreate([], [
            'school_name' => 'SchoolName',
        ]);
    }
}
