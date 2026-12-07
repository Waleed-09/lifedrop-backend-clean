<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class DonorController extends Controller
{
    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * Public donor search with strict AND filtering, eligibility rules, and privacy-safe projection.
     * GET /donors?blood_group=B+&city=Abbottabad
     */
    public function index(Request $request)
    {
        if ($request->has('blood_group')) {
            $request->merge([
                'blood_group' => User::normalizeBloodGroup((string) $request->input('blood_group')),
            ]);
        }

        $query = User::query()
            ->publiclySearchable()
            ->eligible();

        // Strict Blood Group filter (AND condition)
        $bloodGroup = $request->input('blood_group');
        if (filled($bloodGroup) && strtolower((string) $bloodGroup) !== 'all') {
            $query->where('blood_group', $bloodGroup);
        }

        // Strict Location filter (AND condition with nested OR across city, address, district)
        if ($request->filled('city') && strtolower(trim((string) $request->input('city'))) !== 'all') {
            $city = trim((string) $request->input('city'));
            $cleanCity = trim(explode(',', $city)[0]);
            $cleanLike = '%' . strtolower($this->escapeLike($cleanCity)) . '%';
            $fullLike = '%' . strtolower($this->escapeLike($city)) . '%';

            $query->where(function ($q) use ($cleanLike, $fullLike) {
                $applied = false;

                if (Schema::hasColumn('users', 'city')) {
                    $q->whereRaw('LOWER(city) LIKE ?', [$cleanLike])
                        ->orWhereRaw('LOWER(city) LIKE ?', [$fullLike]);
                    $applied = true;
                }

                if (Schema::hasColumn('users', 'address')) {
                    $method = $applied ? 'orWhereRaw' : 'whereRaw';
                    $q->{$method}('LOWER(address) LIKE ?', [$cleanLike])
                        ->orWhereRaw('LOWER(address) LIKE ?', [$fullLike]);
                    $applied = true;
                }

                if (Schema::hasColumn('users', 'district')) {
                    $method = $applied ? 'orWhereRaw' : 'whereRaw';
                    $q->{$method}('LOWER(district) LIKE ?', [$cleanLike])
                        ->orWhereRaw('LOWER(district) LIKE ?', [$fullLike]);
                }
            });
        }

        $donors = $query->latest()
            ->get()
            ->map(fn (User $donor) => $donor->toPublicDonorArray())
            ->values();

        return response()->json($donors);
    }

    /**
     * Distinct active, eligible donor cities available in database.
     * GET /donors/locations
     */
    public function locations()
    {
        $cities = User::query()
            ->publiclySearchable()
            ->eligible()
            ->get(['city', 'address'])
            ->map(fn (User $u) => $u->city ? User::normalizeCity($u->city) : User::extractCityFromAddress($u->address))
            ->filter()
            ->unique()
            ->sort()
            ->values();

        return response()->json($cities);
    }

    /**
     * Mark a donor as completed donation (triggers 90-day recovery cooldown).
     * POST /donors/{id}/mark-donated (Admin or BloodBank only)
     */
    public function markDonated(Request $request, $id)
    {
        $donor = User::where('role', 'donor')->findOrFail($id);

        $now = now();
        $donor->last_donated_at = $now;
        $donor->last_donation_date = $now->toDateString();
        $donor->donation_count = ((int) $donor->donation_count) + 1;
        $donor->save();

        return response()->json([
            'message' => 'Donor marked as donated successfully. 90-day cooldown period active.',
            'donor' => $donor,
            'is_eligible' => false,
            'days_until_eligible' => 90,
            'next_eligible_date' => $now->copy()->addDays(90)->toDateString(),
        ]);
    }

    /**
     * Toggle or update the authenticated donor's availability and profile settings.
     * Supports both empty-body boolean toggle and structured profile updates from Donor Portal.
     */
    public function toggleAvailability(Request $request)
    {
        $user = $request->user();
        abort_unless($user->role === 'donor', 403, 'Only donors have availability status.');

        $profileKeys = [
            'blood_group', 'phone', 'city', 'district', 'address',
            'is_available', 'availability', 'last_donation_date', 'public_consent',
        ];
        $hasPayload = collect($profileKeys)->contains(fn ($key) => $request->exists($key));

        if (! $hasPayload) {
            $nextAvailability = ! ((bool) $user->availability && (bool) ($user->is_available ?? true));
            $user->availability = $nextAvailability;
            if (Schema::hasColumn('users', 'is_available')) {
                $user->is_available = $nextAvailability;
            }
            if (Schema::hasColumn('users', 'public_consent')) {
                $user->public_consent = $nextAvailability ? true : $user->public_consent;
            }
            $user->save();

            return response()->json([
                'availability' => (bool) $user->availability,
                'is_available' => (bool) ($user->is_available ?? $user->availability),
                'searchable_now' => $user->fresh()->isPubliclySearchableNow(),
            ]);
        }

        if ($request->has('blood_group')) {
            $request->merge(['blood_group' => User::normalizeBloodGroup($request->input('blood_group'))]);
        }

        $data = $request->validate([
            'blood_group' => ['sometimes', 'nullable', 'in:O+,O-,A+,A-,B+,B-,AB+,AB-'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'district' => ['sometimes', 'nullable', 'string', 'max:100'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_available' => ['sometimes', 'boolean'],
            'availability' => ['sometimes', 'boolean'],
            'public_consent' => ['sometimes', 'boolean'],
            'last_donation_date' => ['sometimes', 'nullable', 'date', 'before_or_equal:today'],
        ]);

        if (array_key_exists('blood_group', $data) && $data['blood_group'] !== null) {
            $user->blood_group = $data['blood_group'];
        }

        if (array_key_exists('phone', $data)) {
            $user->phone = $data['phone'] ? trim($data['phone']) : null;
        }

        if (array_key_exists('city', $data) || array_key_exists('address', $data)) {
            $rawCity = $data['city'] ?? null;
            $rawAddress = $data['address'] ?? null;
            $normalizedCity = $rawCity
                ? User::normalizeCity($rawCity)
                : User::extractCityFromAddress($rawAddress);

            if ($normalizedCity !== null) {
                $user->city = $normalizedCity;
            }
            if ($rawAddress !== null) {
                $user->address = trim($rawAddress) !== '' ? trim($rawAddress) : $normalizedCity;
            } elseif ($normalizedCity !== null && empty($user->address)) {
                $user->address = $normalizedCity;
            }
            if (array_key_exists('district', $data)) {
                $user->district = User::normalizeCity($data['district']);
            } elseif ($normalizedCity !== null) {
                $user->district = User::inferDistrict($normalizedCity, $user->address) ?? $user->district;
            }
        }

        // Preserve any active admin/recorded 90-day medical cooldown: never allow donor self-edit
        // to erase an active medical cooldown recorded within the past 90 days.
        if (array_key_exists('last_donation_date', $data)) {
            $currentlyInCooldown = ! $user->is_eligible;
            if (! $currentlyInCooldown) {
                if ($data['last_donation_date']) {
                    $user->last_donation_date = $data['last_donation_date'];
                    $user->last_donated_at = \Carbon\Carbon::parse($data['last_donation_date'])->startOfDay();
                } else {
                    $user->last_donation_date = null;
                    $user->last_donated_at = null;
                }
            }
        }

        if ($request->has('availability') || $request->has('is_available')) {
            $nextAvailability = $request->has('availability')
                ? $request->boolean('availability')
                : $request->boolean('is_available');

            $user->availability = $nextAvailability;
            if (Schema::hasColumn('users', 'is_available')) {
                $user->is_available = $nextAvailability;
            }
        }

        if ($request->has('public_consent') && Schema::hasColumn('users', 'public_consent')) {
            $user->public_consent = $request->boolean('public_consent');
            if (! $user->public_consent) {
                $user->availability = false;
                if (Schema::hasColumn('users', 'is_available')) {
                    $user->is_available = false;
                }
            }
        }

        // Clear needs_review if the donor now has complete profile and explicit status
        if (Schema::hasColumn('users', 'needs_review') && ! empty($user->blood_group) && (! empty($user->city) || ! empty($user->address))) {
            $user->needs_review = false;
        }

        $user->save();
        $freshUser = $user->fresh();

        return response()->json([
            'message' => 'Donor profile and availability updated successfully.',
            'availability' => (bool) $freshUser->availability,
            'is_available' => (bool) ($freshUser->is_available ?? $freshUser->availability),
            'searchable_now' => $freshUser->isPubliclySearchableNow(),
            'user' => $freshUser,
        ]);
    }

    /**
     * Find nearby, eligible, blood-group-compatible donors.
     * GET /donors/nearby?blood_group=O+&lat=..&lng=..&radius_km=10
     * If lat/lng are omitted, falls back to strict criteria search.
     */
    public function nearby(Request $request)
    {
        if ($request->has('blood_group')) {
            $request->merge([
                'blood_group' => User::normalizeBloodGroup((string) $request->input('blood_group')),
            ]);
        }

        // If coordinates are not provided, fall back to strict criteria search
        if (! $request->filled('lat') || ! $request->filled('lng')) {
            return $this->index($request);
        }

        $request->validate([
            'blood_group' => ['required', 'in:O+,O-,A+,A-,B+,B-,AB+,AB-'],
            'lat' => ['required', 'numeric'],
            'lng' => ['required', 'numeric'],
            'radius_km' => ['nullable', 'numeric', 'min:1', 'max:100'],
        ]);

        $lat = $request->float('lat');
        $lng = $request->float('lng');
        $radiusKm = $request->float('radius_km', 10);
        $compatibleGroups = User::compatibleDonorGroups((string) $request->input('blood_group'));

        $haversine = '(6371 * acos(cos(radians(?)) * cos(radians(latitude)) * cos(radians(longitude) - radians(?)) + sin(radians(?)) * sin(radians(latitude))))';

        $query = User::query()
            ->publiclySearchable()
            ->eligible()
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->whereIn('blood_group', $compatibleGroups)
            ->selectRaw("*, {$haversine} AS distance_km", [$lat, $lng, $lat]);

        if ($request->filled('city') && strtolower(trim((string) $request->input('city'))) !== 'all') {
            $city = trim((string) $request->input('city'));
            $cleanCity = trim(explode(',', $city)[0]);
            $cleanLike = '%' . strtolower($this->escapeLike($cleanCity)) . '%';
            $fullLike = '%' . strtolower($this->escapeLike($city)) . '%';

            $query->where(function ($q) use ($cleanLike, $fullLike) {
                $applied = false;
                if (Schema::hasColumn('users', 'city')) {
                    $q->whereRaw('LOWER(city) LIKE ?', [$cleanLike])
                        ->orWhereRaw('LOWER(city) LIKE ?', [$fullLike]);
                    $applied = true;
                }
                if (Schema::hasColumn('users', 'address')) {
                    $method = $applied ? 'orWhereRaw' : 'whereRaw';
                    $q->{$method}('LOWER(address) LIKE ?', [$cleanLike])
                        ->orWhereRaw('LOWER(address) LIKE ?', [$fullLike]);
                    $applied = true;
                }
                if (Schema::hasColumn('users', 'district')) {
                    $method = $applied ? 'orWhereRaw' : 'whereRaw';
                    $q->{$method}('LOWER(district) LIKE ?', [$cleanLike])
                        ->orWhereRaw('LOWER(district) LIKE ?', [$fullLike]);
                }
            });
        }

        $donors = $query->orderBy('distance_km')
            ->get()
            ->filter(fn ($donor) => $donor->distance_km !== null && (float) $donor->distance_km <= $radiusKm)
            ->map(fn (User $donor) => $donor->toPublicDonorArray((float) $donor->distance_km))
            ->values();

        return response()->json($donors);
    }
}
