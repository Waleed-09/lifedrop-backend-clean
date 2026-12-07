<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RepairDonorVisibility extends Command
{
    protected $signature = 'donors:repair-visibility {--apply : Apply safe non-ambiguous repairs and flag uncertain records for review}';

    protected $description = 'Inspect and safely repair donor city/normalization gaps after schema changes while keeping uncertain consent/verification records out of public search.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $hasIsAvailable = Schema::hasColumn('users', 'is_available');
        $hasIsVerified = Schema::hasColumn('users', 'is_verified');
        $hasNeedsReview = Schema::hasColumn('users', 'needs_review');
        $hasPublicConsent = Schema::hasColumn('users', 'public_consent');
        $hasDistrict = Schema::hasColumn('users', 'district');

        $donors = User::where('role', 'donor')->orderBy('id')->get();

        $counts = [
            'total_donors' => $donors->count(),
            'already_healthy' => 0,
            'paused_or_opted_out' => 0,
            'safe_city_backfilled' => 0,
            'safe_normalization_updated' => 0,
            'uncertain_flagged_hidden' => 0,
            'affected_ids_safe' => [],
            'affected_ids_flagged' => [],
        ];

        $this->info($apply ? 'Running donor visibility repair (--apply mode)...' : 'Running donor visibility audit (--dry-run mode, no database writes)...');

        DB::transaction(function () use (
            $donors,
            $apply,
            $hasIsAvailable,
            $hasIsVerified,
            $hasNeedsReview,
            $hasPublicConsent,
            $hasDistrict,
            &$counts
        ) {
            foreach ($donors as $donor) {
                $avail = (bool) $donor->availability;
                $isAvail = $hasIsAvailable ? (bool) $donor->is_available : $avail;
                $isVerified = $hasIsVerified ? (bool) $donor->is_verified : true;
                $hasConsent = $hasPublicConsent ? (bool) $donor->public_consent : $avail;

                $normalizedGroup = User::normalizeBloodGroup($donor->blood_group);
                $validGroup = in_array($normalizedGroup, ['O+', 'O-', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-'], true);
                $extractedCity = $donor->city ? User::normalizeCity($donor->city) : User::extractCityFromAddress($donor->address);
                $inferredDistrict = $hasDistrict ? ($donor->district ?: User::inferDistrict($extractedCity, $donor->address)) : null;

                $hasConflictAvailability = $hasIsAvailable && ($avail !== $isAvail);
                $hasConsentMismatch = ($avail || $isAvail) && $hasPublicConsent && ! $hasConsent;
                $isUncertain = $hasConflictAvailability || $hasConsentMismatch || ! $isVerified || ! $validGroup || empty($extractedCity);

                if ($isUncertain) {
                    $availInt = (int) $avail;
                    $isAvailInt = (int) $isAvail;
                    $counts['uncertain_flagged_hidden']++;
                    $counts['affected_ids_flagged'][] = [
                        'id' => $donor->id,
                        'name' => $donor->name,
                        'reason' => collect([
                            $hasConflictAvailability ? "availability({$availInt})!=is_available({$isAvailInt})" : null,
                            $hasConsentMismatch ? 'available_without_public_consent' : null,
                            ! $isVerified ? 'unverified' : null,
                            ! $validGroup ? 'missing_or_invalid_blood_group' : null,
                            empty($extractedCity) ? 'missing_location' : null,
                        ])->filter()->implode(', '),
                    ];

                    if ($apply) {
                        $updates = [];
                        if ($hasNeedsReview) {
                            $updates['needs_review'] = true;
                        }
                        // Never infer consent or publish conflicted/unverified donors; force conflicting availability hidden.
                        if ($hasConflictAvailability || $hasConsentMismatch) {
                            $updates['availability'] = false;
                            if ($hasIsAvailable) {
                                $updates['is_available'] = false;
                            }
                            if ($hasPublicConsent) {
                                $updates['public_consent'] = false;
                            }
                        }
                        if (! empty($updates)) {
                            User::where('id', $donor->id)->update($updates);
                        }
                    }

                    continue;
                }

                // Intentionally paused or opted-out donor (availability=0, is_available=0, public_consent=0):
                // never infer consent or enable availability; keep hidden.
                if (! $avail && ! $isAvail) {
                    $counts['paused_or_opted_out']++;
                    continue;
                }

                // Unambiguous opted-in donor: check safe city backfill or normalization updates
                $updates = [];
                if (empty($donor->city) && ! empty($extractedCity)) {
                    $updates['city'] = $extractedCity;
                    $counts['safe_city_backfilled']++;
                } elseif (! empty($donor->city) && $donor->city !== $extractedCity) {
                    $updates['city'] = $extractedCity;
                    $counts['safe_normalization_updated']++;
                }

                if ($validGroup && $donor->blood_group !== $normalizedGroup) {
                    $updates['blood_group'] = $normalizedGroup;
                    $counts['safe_normalization_updated']++;
                }

                if ($hasDistrict && empty($donor->district) && ! empty($inferredDistrict)) {
                    $updates['district'] = $inferredDistrict;
                    $counts['safe_normalization_updated']++;
                }

                if (! empty($updates)) {
                    $counts['affected_ids_safe'][] = $donor->id;
                    if ($apply) {
                        User::where('id', $donor->id)->update($updates);
                    }
                } else {
                    $counts['already_healthy']++;
                }
            }
        });

        $this->table(
            ['Metric', 'Count'],
            [
                ['Total donor records inspected', $counts['total_donors']],
                ['Already healthy & searchable', $counts['already_healthy']],
                ['Paused / opted-out (kept hidden, consent not inferred)', $counts['paused_or_opted_out']],
                ['Safe city backfills (city NULL -> extracted from address)', $counts['safe_city_backfilled']],
                ['Safe normalization updates (casing/district)', $counts['safe_normalization_updated']],
                ['Uncertain consent/verification/profile flagged & kept hidden', $counts['uncertain_flagged_hidden']],
            ]
        );

        if (! empty($counts['affected_ids_safe'])) {
            $this->line('Safe repair donor IDs: ' . implode(', ', $counts['affected_ids_safe']));
        }

        if (! empty($counts['affected_ids_flagged'])) {
            $this->warn('Uncertain donor records kept out of public search (flag for review):');
            $this->table(['ID', 'Name', 'Reason'], $counts['affected_ids_flagged']);
        }

        return self::SUCCESS;
    }
}
