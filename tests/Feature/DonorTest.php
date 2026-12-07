<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DonorTest extends TestCase
{
    use RefreshDatabase;

    public function test_donor_can_toggle_availability(): void
    {
        $donor = User::factory()->create([
            'role' => 'donor',
            'availability' => false,
        ]);
        $token = $donor->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->patchJson('/api/v1/donors/me/availability');

        $response->assertStatus(200)
            ->assertJson(['availability' => true]);

        $this->assertDatabaseHas('users', [
            'id' => $donor->id,
            'availability' => true,
        ]);
    }

    public function test_can_search_nearby_compatible_donors(): void
    {
        // Eligible donor within 2km
        User::factory()->create([
            'name' => 'Nearby Donor',
            'role' => 'donor',
            'blood_group' => 'O-',
            'availability' => true,
            'is_available' => true,
            'public_consent' => true,
            'latitude' => 34.1500,
            'longitude' => 73.2100,
            'last_donation_date' => null,
        ]);

        // Far away donor (>50km)
        User::factory()->create([
            'name' => 'Far Donor',
            'role' => 'donor',
            'blood_group' => 'O-',
            'availability' => true,
            'is_available' => true,
            'public_consent' => true,
            'latitude' => 35.0000,
            'longitude' => 74.0000,
            'last_donation_date' => null,
        ]);

        $requesterUser = User::factory()->create(['role' => 'recipient', 'availability' => false]);
        $token = $requesterUser->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/donors/nearby?blood_group=' . urlencode('A+') . '&lat=34.1510&lng=73.2110&radius_km=10');

        $response->assertStatus(200)
            ->assertJsonCount(1)
            ->assertJsonFragment(['name' => 'Nearby Donor']);
    }

    public function test_strict_multi_criteria_search_returns_only_matching_blood_and_location(): void
    {
        // Donor 1: B+ in Abbottabad
        User::factory()->create([
            'name' => 'Abbottabad B+ Donor',
            'role' => 'donor',
            'blood_group' => 'B+',
            'city' => 'Abbottabad',
            'address' => 'Main Mansehra Road, Abbottabad',
            'availability' => true,
            'is_available' => true,
            'public_consent' => true,
        ]);

        // Donor 2: B+ in Buner (Totalai)
        User::factory()->create([
            'name' => 'Buner B+ Donor',
            'role' => 'donor',
            'blood_group' => 'B+',
            'city' => 'Buner',
            'address' => 'Totalai, Tehsil Mandanr, Buner',
            'availability' => true,
            'is_available' => true,
            'public_consent' => true,
        ]);

        // Donor 3: A+ in Abbottabad
        User::factory()->create([
            'name' => 'Abbottabad A+ Donor',
            'role' => 'donor',
            'blood_group' => 'A+',
            'city' => 'Abbottabad',
            'address' => 'Supply, Abbottabad',
            'availability' => true,
            'is_available' => true,
            'public_consent' => true,
        ]);

        // Donor 4: B+ in Abbottabad but unavailable
        User::factory()->create([
            'name' => 'Unavailable Abbottabad B+ Donor',
            'role' => 'donor',
            'blood_group' => 'B+',
            'city' => 'Abbottabad',
            'availability' => false,
            'is_available' => false,
            'public_consent' => false,
        ]);

        // Search: blood_group = B+ AND city = Abbottabad
        $response = $this->getJson('/api/v1/donors?blood_group=' . urlencode('B+') . '&city=Abbottabad');

        $response->assertStatus(200)
            ->assertJsonCount(1)
            ->assertJsonFragment(['name' => 'Abbottabad B+ Donor'])
            ->assertJsonMissing(['name' => 'Buner B+ Donor'])
            ->assertJsonMissing(['name' => 'Abbottabad A+ Donor'])
            ->assertJsonMissing(['name' => 'Unavailable Abbottabad B+ Donor']);

        // Same test on /donors/nearby endpoint without coordinates
        $nearbyResponse = $this->getJson('/api/v1/donors/nearby?blood_group=' . urlencode('B+') . '&city=Abbottabad');
        $nearbyResponse->assertStatus(200)
            ->assertJsonCount(1)
            ->assertJsonFragment(['name' => 'Abbottabad B+ Donor']);
    }

    public function test_search_returns_empty_when_no_donor_matches_location(): void
    {
        User::factory()->create([
            'name' => 'Buner B+ Donor',
            'role' => 'donor',
            'blood_group' => 'B+',
            'city' => 'Buner',
            'address' => 'Nawagai, Tehsil Mandanr, Buner',
            'availability' => true,
            'is_available' => true,
            'public_consent' => true,
        ]);

        // Search for B+ in Karachi (should return empty array, NOT Buner donor)
        $response = $this->getJson('/api/v1/donors?blood_group=' . urlencode('B+') . '&city=Karachi');

        $response->assertStatus(200)
            ->assertJsonCount(0);
    }

    public function test_donor_cooldown_eligibility_logic(): void
    {
        // Eligible donor (never donated)
        $donorNever = User::factory()->create([
            'role' => 'donor',
            'last_donated_at' => null,
            'last_donation_date' => null,
        ]);
        $this->assertTrue($donorNever->is_eligible);
        $this->assertEquals(0, $donorNever->days_until_eligible);

        // Eligible donor (donated 95 days ago)
        $donorOld = User::factory()->create([
            'role' => 'donor',
            'last_donated_at' => now()->subDays(95),
        ]);
        $this->assertTrue($donorOld->is_eligible);
        $this->assertEquals(0, $donorOld->days_until_eligible);

        // Ineligible donor in cooldown (donated 10 days ago)
        $donorCooling = User::factory()->create([
            'role' => 'donor',
            'last_donated_at' => now()->subDays(10),
        ]);
        $this->assertFalse($donorCooling->is_eligible);
        $this->assertGreaterThan(70, $donorCooling->days_until_eligible);
        $this->assertLessThanOrEqual(80, $donorCooling->days_until_eligible);
    }

    public function test_ineligible_donor_in_cooldown_is_excluded_from_search(): void
    {
        // Eligible B+ in Abbottabad
        User::factory()->create([
            'name' => 'Eligible Donor',
            'role' => 'donor',
            'blood_group' => 'B+',
            'city' => 'Abbottabad',
            'availability' => true,
            'is_available' => true,
            'public_consent' => true,
            'last_donated_at' => now()->subDays(100),
        ]);

        // Cooling down B+ in Abbottabad (donated 20 days ago)
        User::factory()->create([
            'name' => 'Cooldown Donor',
            'role' => 'donor',
            'blood_group' => 'B+',
            'city' => 'Abbottabad',
            'availability' => true,
            'is_available' => true,
            'public_consent' => true,
            'last_donated_at' => now()->subDays(20),
        ]);

        $response = $this->getJson('/api/v1/donors?blood_group=' . urlencode('B+') . '&city=Abbottabad');

        $response->assertStatus(200)
            ->assertJsonCount(1)
            ->assertJsonFragment(['name' => 'Eligible Donor'])
            ->assertJsonMissing(['name' => 'Cooldown Donor']);
    }

    public function test_can_mark_donor_as_donated(): void
    {
        $donor = User::factory()->create([
            'role' => 'donor',
            'last_donated_at' => null,
            'donation_count' => 0,
        ]);

        // Unauthenticated and non-admin callers cannot trigger cooldown
        $this->postJson('/api/v1/donors/' . $donor->id . '/mark-donated')
            ->assertStatus(401);

        $donorToken = $donor->createToken('donor')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer ' . $donorToken)
            ->postJson('/api/v1/donors/' . $donor->id . '/mark-donated')
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();

        $admin = User::factory()->create(['role' => 'admin']);
        $adminToken = $admin->createToken('admin')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/v1/donors/' . $donor->id . '/mark-donated');

        $response->assertStatus(200)
            ->assertJson([
                'is_eligible' => false,
                'days_until_eligible' => 90,
            ]);

        $donor->refresh();
        $this->assertNotNull($donor->last_donated_at);
        $this->assertEquals(1, $donor->donation_count);
        $this->assertFalse($donor->is_eligible);
    }

    public function test_can_fetch_distinct_donor_locations(): void
    {
        User::factory()->create([
            'role' => 'donor',
            'city' => 'Abbottabad',
            'blood_group' => 'B+',
            'availability' => true,
            'is_available' => true,
            'is_verified' => true,
            'public_consent' => true,
        ]);
        User::factory()->create([
            'role' => 'donor',
            'city' => 'Buner',
            'blood_group' => 'O+',
            'availability' => true,
            'is_available' => true,
            'is_verified' => true,
            'public_consent' => true,
        ]);
        User::factory()->create([
            'role' => 'donor',
            'city' => 'Peshawar',
            'blood_group' => 'A+',
            'availability' => true,
            'is_available' => true,
            'is_verified' => true,
            'public_consent' => true,
        ]);

        $response = $this->getJson('/api/v1/donors/locations');

        $response->assertStatus(200)
            ->assertJson(['Abbottabad', 'Buner', 'Peshawar']);
    }

    public function test_registered_donor_saving_profile_stays_searchable_and_public_api_hides_private_fields(): void
    {
        $signup = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Visibility Regression Donor',
            'email' => 'vis.donor@example.com',
            'phone' => '03009998877',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'donor',
            'blood_group' => 'O-',
            'city' => 'Chinglai',
            'address' => 'Chinglai, Tehsil Mandanr, Buner',
        ]);
        $signup->assertStatus(201);
        $donorToken = $signup->json('token');

        // Saving Donor Portal profile with is_available=true must NOT invert availability
        $update = $this->withHeader('Authorization', 'Bearer ' . $donorToken)
            ->patchJson('/api/v1/donors/me/availability', [
                'blood_group' => 'O-',
                'phone' => '03009998877',
                'city' => 'Chinglai',
                'address' => 'Chinglai',
                'is_available' => true,
            ]);
        $update->assertStatus(200)
            ->assertJson([
                'availability' => true,
                'is_available' => true,
                'searchable_now' => true,
            ]);

        // Signed-out search finds donor, and location is listed in /donors/locations
        $this->getJson('/api/v1/donors/locations')
            ->assertStatus(200)
            ->assertJsonFragment(['Chinglai']);

        $searchRes = $this->getJson('/api/v1/donors?blood_group=O-&city=Chinglai');
        $searchRes->assertStatus(200)
            ->assertJsonCount(1)
            ->assertJsonFragment(['name' => 'Visibility Regression Donor', 'blood_group' => 'O-', 'city' => 'Chinglai'])
            ->assertJsonMissing(['email' => 'vis.donor@example.com'])
            ->assertJsonMissing(['phone' => '03009998877']);

        $first = $searchRes->json(0);
        $this->assertArrayNotHasKey('email', $first);
        $this->assertArrayNotHasKey('phone', $first);
        $this->assertArrayNotHasKey('latitude', $first);
        $this->assertArrayNotHasKey('longitude', $first);
        $this->assertArrayNotHasKey('address', $first);
        $this->assertArrayNotHasKey('last_donated_at', $first);
        $this->assertArrayNotHasKey('last_donation_date', $first);

        // Regular signed-in recipient also finds the donor
        $recipient = User::factory()->create(['role' => 'recipient']);
        $recipientToken = $recipient->createToken('rec')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer ' . $recipientToken)
            ->getJson('/api/v1/donors?blood_group=O-&city=Chinglai')
            ->assertStatus(200)
            ->assertJsonCount(1);
    }

    public function test_conflicting_and_unverified_and_ineligible_records_stay_hidden_from_public_search_but_visible_to_admin(): void
    {
        // Uncertain pre-change record: availability=0, is_available=1
        $conflict = User::factory()->create([
            'name' => 'Legacy Conflict Donor',
            'role' => 'donor',
            'blood_group' => 'B+',
            'city' => 'Abbottabad',
            'availability' => false,
            'is_available' => true,
            'is_verified' => true,
        ]);

        // Unverified donor
        $unverified = User::factory()->create([
            'name' => 'Unverified Donor',
            'role' => 'donor',
            'blood_group' => 'B+',
            'city' => 'Abbottabad',
            'availability' => true,
            'is_available' => true,
            'is_verified' => false,
        ]);

        // Cooling down donor (even if include_ineligible=1 is passed publicly)
        User::factory()->create([
            'name' => 'Cooldown Donor',
            'role' => 'donor',
            'blood_group' => 'B+',
            'city' => 'Abbottabad',
            'availability' => true,
            'is_available' => true,
            'is_verified' => true,
            'last_donated_at' => now()->subDays(10),
        ]);

        // Public search must exclude all three
        $this->getJson('/api/v1/donors?blood_group=B%2B&city=Abbottabad&include_ineligible=1')
            ->assertStatus(200)
            ->assertJsonCount(0);

        // Admin still sees all donors
        $admin = User::factory()->create(['role' => 'admin']);
        $adminToken = $admin->createToken('admin')->plainTextToken;
        $adminRes = $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->getJson('/api/v1/admin/donors');

        $adminRes->assertStatus(200)
            ->assertJsonFragment(['name' => 'Legacy Conflict Donor'])
            ->assertJsonFragment(['name' => 'Unverified Donor'])
            ->assertJsonFragment(['name' => 'Cooldown Donor']);

        // Repair command dry-run must not enable the conflicting donor
        $this->artisan('donors:repair-visibility')->assertExitCode(0);
        $this->artisan('donors:repair-visibility --apply')->assertExitCode(0);

        $conflict->refresh();
        $unverified->refresh();
        $this->assertTrue($conflict->needs_review);
        $this->assertFalse($conflict->availability);
        $this->assertTrue($unverified->needs_review);
        $this->getJson('/api/v1/donors?blood_group=B%2B&city=Abbottabad')
            ->assertStatus(200)
            ->assertJsonCount(0);
    }

    public function test_repair_command_safely_backfills_unambiguous_legacy_city_without_touching_uncertain_records(): void
    {
        $unambiguous = User::factory()->create([
            'name' => 'Pre-Change Unambiguous',
            'role' => 'donor',
            'blood_group' => 'A+',
            'city' => null,
            'address' => 'Abbottabad, PK',
            'availability' => true,
            'is_available' => true,
            'is_verified' => true,
            'public_consent' => true,
        ]);

        // Paused / non-consenting donor must stay hidden and NEVER get consent inferred
        $optedOut = User::factory()->create([
            'name' => 'Legacy Opted Out',
            'role' => 'donor',
            'blood_group' => 'A+',
            'city' => 'Abbottabad',
            'availability' => false,
            'is_available' => false,
            'is_verified' => true,
            'public_consent' => false,
        ]);

        // Conflicted donor with availability=1, is_available=0
        $reverseConflict = User::factory()->create([
            'name' => 'Reverse Conflict Donor',
            'role' => 'donor',
            'blood_group' => 'A+',
            'city' => 'Abbottabad',
            'availability' => true,
            'is_available' => false,
            'is_verified' => true,
            'public_consent' => false,
        ]);

        // Dry run keeps city null and leaves conflicted/opted-out hidden
        $this->artisan('donors:repair-visibility')->assertExitCode(0);
        $this->assertNull($unambiguous->fresh()->city);

        // Apply populates clean city ONLY for unambiguous donor, never infers consent
        $this->artisan('donors:repair-visibility --apply')->assertExitCode(0);
        $this->assertEquals('Abbottabad', $unambiguous->fresh()->city);
        $this->assertFalse($optedOut->fresh()->public_consent);
        $this->assertFalse($optedOut->fresh()->availability);
        $this->assertTrue($reverseConflict->fresh()->needs_review);
        $this->assertFalse($reverseConflict->fresh()->public_consent);
        $this->assertFalse($reverseConflict->fresh()->availability);

        $this->getJson('/api/v1/donors?blood_group=A%2B&city=Abbottabad')
            ->assertStatus(200)
            ->assertJsonCount(1)
            ->assertJsonFragment(['name' => 'Pre-Change Unambiguous'])
            ->assertJsonMissing(['name' => 'Legacy Opted Out'])
            ->assertJsonMissing(['name' => 'Reverse Conflict Donor']);
    }

    public function test_non_opted_in_and_unverified_donors_stay_out_of_search_nearby_locations_stats_and_matching(): void
    {
        // Eligible, consented, verified donor
        $consented = User::factory()->create([
            'name' => 'Visible Consented Donor',
            'role' => 'donor',
            'blood_group' => 'O-',
            'city' => 'Totalai',
            'address' => 'Totalai, Tehsil Mandanr, Buner',
            'latitude' => 34.385,
            'longitude' => 72.520,
            'availability' => true,
            'is_available' => true,
            'is_verified' => true,
            'public_consent' => true,
        ]);

        // Registered donor who unchecked public_consent (even if coordinates exist)
        $optedOutRes = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Hidden Unconsented Donor',
            'email' => 'hidden.consent@example.com',
            'phone' => '03005556677',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'donor',
            'blood_group' => 'O-',
            'city' => 'Rega',
            'latitude' => 34.386,
            'longitude' => 72.521,
            'public_consent' => false,
        ]);
        $optedOutRes->assertStatus(201);
        $optedOutId = $optedOutRes->json('user.id');

        // Unverified donor (badge revoked by admin)
        $unverified = User::factory()->create([
            'name' => 'Hidden Revoked Badge Donor',
            'role' => 'donor',
            'blood_group' => 'O-',
            'city' => 'Amazai',
            'latitude' => 34.387,
            'longitude' => 72.522,
            'availability' => true,
            'is_available' => true,
            'is_verified' => false,
            'public_consent' => true,
        ]);

        // 1. Excluded from /donors and /donors/search
        $this->getJson('/api/v1/donors?blood_group=O-')
            ->assertStatus(200)
            ->assertJsonCount(1)
            ->assertJsonFragment(['name' => 'Visible Consented Donor'])
            ->assertJsonMissing(['name' => 'Hidden Unconsented Donor'])
            ->assertJsonMissing(['name' => 'Hidden Revoked Badge Donor']);

        $this->getJson('/api/v1/donors/search?blood_group=O-')
            ->assertStatus(200)
            ->assertJsonCount(1)
            ->assertJsonFragment(['name' => 'Visible Consented Donor']);

        // 2. Excluded from /donors/nearby (with coordinates)
        $this->getJson('/api/v1/donors/nearby?blood_group=O-&lat=34.385&lng=72.520&radius_km=25')
            ->assertStatus(200)
            ->assertJsonCount(1)
            ->assertJsonFragment(['name' => 'Visible Consented Donor'])
            ->assertJsonMissing(['name' => 'Hidden Unconsented Donor'])
            ->assertJsonMissing(['name' => 'Hidden Revoked Badge Donor']);

        // 3. Excluded from /donors/locations
        $this->getJson('/api/v1/donors/locations')
            ->assertStatus(200)
            ->assertExactJson(['Totalai']);

        // 4. Excluded from /api/v1/stats active_donors count
        $this->getJson('/api/v1/stats')
            ->assertStatus(200)
            ->assertJsonPath('active_donors', 1);

        // 5. Excluded from MatchDonorsJob matching
        $requester = User::factory()->create(['role' => 'recipient']);
        $bloodReq = \App\Models\BloodRequest::create([
            'requester_id' => $requester->id,
            'blood_group' => 'O-',
            'units' => 1,
            'hospital' => 'Karam Shah Hospital',
            'latitude' => 34.385,
            'longitude' => 72.520,
            'urgency' => 'critical',
            'status' => 'open',
        ]);
        \App\Jobs\MatchDonorsJob::dispatchSync($bloodReq);

        $this->assertDatabaseHas('request_donor', [
            'blood_request_id' => $bloodReq->id,
            'donor_id' => $consented->id,
        ]);
        $this->assertDatabaseMissing('request_donor', [
            'blood_request_id' => $bloodReq->id,
            'donor_id' => $optedOutId,
        ]);
        $this->assertDatabaseMissing('request_donor', [
            'blood_request_id' => $bloodReq->id,
            'donor_id' => $unverified->id,
        ]);
    }
}
