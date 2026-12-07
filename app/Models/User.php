<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name', 'email', 'password', 'phone', 'role', 'blood_group',
        'latitude', 'longitude', 'address', 'city', 'district',
        'availability', 'is_available', 'is_verified', 'needs_review', 'public_consent',
        'last_donation_date', 'last_donated_at', 'donation_count', 'status',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected $appends = ['is_eligible', 'days_until_eligible'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_donation_date' => 'date',
            'last_donated_at' => 'datetime',
            'availability' => 'boolean',
            'is_available' => 'boolean',
            'is_verified' => 'boolean',
            'needs_review' => 'boolean',
            'public_consent' => 'boolean',
            'password' => 'hashed',
        ];
    }

    // ---- normalization helpers ----

    public static function normalizeBloodGroup(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $clean = strtoupper(str_replace(' ', '+', trim($value)));

        return $clean !== '' ? $clean : null;
    }

    public static function normalizeCity(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim(preg_replace('/\s+/', ' ', $value) ?? '');
        if ($trimmed === '') {
            return null;
        }

        // Remove common trailing country markers like ", PK" or ", Pakistan"
        $cleaned = preg_replace('/,\s*(pk|pakistan|kpk)$/i', '', $trimmed) ?? $trimmed;
        $cleaned = trim($cleaned, " ,\t\n\r\0\x0B");

        if ($cleaned === '') {
            return null;
        }

        // Handle "Area, Tehsil Mandanr, Buner" by keeping primary city/town if it contains Tehsil Mandanr
        if (str_contains(strtolower($cleaned), 'tehsil mandanr')) {
            $primary = trim(explode(',', $cleaned)[0]);
            if ($primary !== '') {
                $cleaned = $primary;
            }
        }

        return ucwords(strtolower($cleaned));
    }

    public static function extractCityFromAddress(?string $address): ?string
    {
        if ($address === null) {
            return null;
        }

        $trimmed = trim($address);
        if ($trimmed === '') {
            return null;
        }

        $stripped = preg_replace('/,\s*(pk|pakistan|kpk)$/i', '', $trimmed) ?? $trimmed;
        $parts = array_values(array_filter(array_map('trim', explode(',', $stripped))));
        if (empty($parts)) {
            return null;
        }

        if (str_contains(strtolower($stripped), 'tehsil mandanr')) {
            return ucwords(strtolower($parts[0]));
        }

        if (count($parts) === 1) {
            return ucwords(strtolower($parts[0]));
        }

        // For addresses like "Main Street, Abbottabad", prefer the city/locality segment
        return ucwords(strtolower(end($parts)));
    }

    public static function inferDistrict(?string $city, ?string $address = null): ?string
    {
        $combined = strtolower(trim(($city ?? '') . ' ' . ($address ?? '')));
        if ($combined === '') {
            return null;
        }

        $mandanrKeywords = ['nawagai', 'totalai', 'balo khan', 'chinglai', 'rega', 'amazai', 'mandanr', 'buner'];
        foreach ($mandanrKeywords as $kw) {
            if (str_contains($combined, $kw)) {
                return 'Buner';
            }
        }

        return null;
    }

    // ---- relationships ----

    public function bloodRequests()
    {
        return $this->hasMany(BloodRequest::class, 'requester_id');
    }

    public function donations()
    {
        return $this->hasMany(Donation::class, 'donor_id');
    }

    public function inventory()
    {
        return $this->hasMany(Inventory::class, 'blood_bank_id');
    }

    public function matchedRequests()
    {
        return $this->belongsToMany(BloodRequest::class, 'request_donor', 'donor_id', 'blood_request_id')
            ->withPivot(['status', 'responded_at'])
            ->withTimestamps();
    }

    // ---- scopes ----

    public function scopeDonors($query)
    {
        return $query->where('role', 'donor');
    }

    public function scopeAvailable($query)
    {
        return $query->where(function ($q) {
            $hasAvail = Schema::hasColumn('users', 'availability');
            $hasIsAvail = Schema::hasColumn('users', 'is_available');

            if ($hasAvail && $hasIsAvail) {
                $q->where('availability', true)
                    ->where('is_available', true);
            } elseif ($hasAvail) {
                $q->where('availability', true);
            } elseif ($hasIsAvail) {
                $q->where('is_available', true);
            }
        });
    }

    /**
     * Strict public search visibility scope:
     * Only active, consented/available, verified, non-flagged donors with complete blood group and location.
     */
    public function scopePubliclySearchable($query)
    {
        $query->where('role', 'donor')
            ->where('status', 'active')
            ->whereNotNull('blood_group')
            ->where('blood_group', '!=', '')
            ->where(function ($loc) {
                $loc->where(function ($sub) {
                    if (Schema::hasColumn('users', 'city')) {
                        $sub->whereNotNull('city')->where('city', '!=', '');
                    }
                })->orWhere(function ($sub) {
                    $sub->whereNotNull('address')->where('address', '!=', '');
                })->orWhere(function ($sub) {
                    $sub->whereNotNull('latitude')->whereNotNull('longitude');
                });
            })
            ->available();

        if (Schema::hasColumn('users', 'is_verified')) {
            $query->where('is_verified', true);
        }

        if (Schema::hasColumn('users', 'needs_review')) {
            $query->where('needs_review', false);
        }

        if (Schema::hasColumn('users', 'public_consent')) {
            $query->where('public_consent', true);
        }

        return $query;
    }

    public function scopeEligible($query)
    {
        $ninetyDaysAgo = now()->subDays(90);

        return $query->where(function ($q) use ($ninetyDaysAgo) {
            if (Schema::hasColumn('users', 'last_donated_at')) {
                $q->where(function ($sub) {
                    $sub->whereNull('last_donated_at')
                        ->whereNull('last_donation_date');
                })->orWhere(function ($sub) use ($ninetyDaysAgo) {
                    $sub->whereNotNull('last_donated_at')
                        ->where('last_donated_at', '<=', $ninetyDaysAgo);
                })->orWhere(function ($sub) use ($ninetyDaysAgo) {
                    $sub->whereNull('last_donated_at')
                        ->whereNotNull('last_donation_date')
                        ->where('last_donation_date', '<=', $ninetyDaysAgo);
                });
            } else {
                $q->whereNull('last_donation_date')
                    ->orWhere('last_donation_date', '<=', $ninetyDaysAgo);
            }
        });
    }

    public function getIsEligibleAttribute(): bool
    {
        $date = $this->last_donated_at ?? $this->last_donation_date;
        if (! $date) {
            return true;
        }

        return \Carbon\Carbon::parse($date)->addDays(90)->isPast();
    }

    public function getDaysUntilEligibleAttribute(): int
    {
        $date = $this->last_donated_at ?? $this->last_donation_date;
        if (! $date) {
            return 0;
        }

        $nextEligible = \Carbon\Carbon::parse($date)->addDays(90);
        if ($nextEligible->isPast()) {
            return 0;
        }

        return (int) ceil(now()->diffInSeconds($nextEligible, false) / 86400);
    }

    public function isPubliclySearchableNow(): bool
    {
        $availOk = (bool) ($this->availability ?? true) && (bool) ($this->is_available ?? true);
        $verifiedOk = ! Schema::hasColumn('users', 'is_verified') || (bool) $this->is_verified;
        $reviewOk = ! Schema::hasColumn('users', 'needs_review') || ! (bool) $this->needs_review;
        $consentOk = ! Schema::hasColumn('users', 'public_consent') || (bool) $this->public_consent;
        $locationOk = ! empty($this->city)
            || ! empty($this->address)
            || ($this->latitude !== null && $this->longitude !== null);

        return $this->role === 'donor'
            && $this->status === 'active'
            && ! empty($this->blood_group)
            && $locationOk
            && $availOk
            && $verifiedOk
            && $reviewOk
            && $consentOk
            && $this->is_eligible;
    }

    /**
     * Publicly approved donor representation. Never exposes phone, email, exact coordinates,
     * street address, or exact health/donation timestamps.
     */
    public function toPublicDonorArray(?float $distanceKm = null): array
    {
        $publicCity = $this->city ?: self::extractCityFromAddress($this->address);

        $payload = [
            'id' => $this->id,
            'name' => $this->name,
            'blood_group' => $this->blood_group,
            'city' => $publicCity,
            'district' => $this->district ?: self::inferDistrict($publicCity, $this->address),
            'is_available' => (bool) ($this->availability && ($this->is_available ?? true)),
            'availability' => (bool) ($this->availability && ($this->is_available ?? true)),
            'is_verified' => (bool) ($this->is_verified ?? true),
            'is_eligible' => (bool) $this->is_eligible,
            'days_until_eligible' => (int) $this->days_until_eligible,
            'donation_count' => (int) ($this->donation_count ?? 0),
        ];

        if ($distanceKm !== null) {
            $payload['distance_km'] = round($distanceKm, 1);
        }

        return $payload;
    }

    // blood-group compatibility: which donor groups can give to $recipientGroup
    public static function compatibleDonorGroups(string $recipientGroup): array
    {
        return match ($recipientGroup) {
            'O+' => ['O+', 'O-'],
            'O-' => ['O-'],
            'A+' => ['A+', 'A-', 'O+', 'O-'],
            'A-' => ['A-', 'O-'],
            'B+' => ['B+', 'B-', 'O+', 'O-'],
            'B-' => ['B-', 'O-'],
            'AB+' => ['O+', 'O-', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-'],
            'AB-' => ['O-', 'A-', 'B-', 'AB-'],
            default => [],
        };
    }
}
