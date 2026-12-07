<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_signup_as_donor(): void
    {
        $response = $this->postJson('/api/v1/auth/signup', [
            'name' => 'John Donor',
            'email' => 'johndonor@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'donor',
            'blood_group' => 'O+',
            'latitude' => 34.15,
            'longitude' => 73.21,
            'address' => 'Main Street, Abbottabad',
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'user' => ['id', 'name', 'email', 'role', 'availability'],
                'token',
            ]);

        $this->assertDatabaseHas('users', [
            'email' => 'johndonor@example.com',
            'role' => 'donor',
            'availability' => true,
            'is_available' => true,
            'is_verified' => true,
            'public_consent' => true,
            'needs_review' => false,
            'city' => 'Abbottabad',
        ]);
    }

    public function test_donor_signup_respects_checked_unchecked_and_omitted_public_consent_and_verification_policy(): void
    {
        // 1. Checked public_consent=true -> verified per existing policy and searchable
        $checked = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Consented Donor',
            'email' => 'consented.donor@example.com',
            'phone' => '03001112233',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'donor',
            'blood_group' => 'O-',
            'city' => 'Totalai',
            'public_consent' => true,
            'is_available' => true,
        ]);
        $checked->assertStatus(201)
            ->assertJsonPath('user.is_verified', true)
            ->assertJsonPath('user.public_consent', true)
            ->assertJsonPath('user.availability', true)
            ->assertJsonPath('user.is_available', true)
            ->assertJsonPath('searchable_now', true);

        // 2. Unchecked public_consent=false -> remains hidden even if is_available=true is injected
        $unchecked = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Opted Out Donor',
            'email' => 'optedout.donor@example.com',
            'phone' => '03004445566',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'donor',
            'blood_group' => 'AB-',
            'city' => 'Rega',
            'latitude' => 34.415,
            'longitude' => 72.45,
            'public_consent' => false,
            'is_available' => true,
        ]);
        $unchecked->assertStatus(201)
            ->assertJsonPath('user.is_verified', true)
            ->assertJsonPath('user.public_consent', false)
            ->assertJsonPath('user.availability', false)
            ->assertJsonPath('user.is_available', false)
            ->assertJsonPath('searchable_now', false);

        // 3. Omitted public_consent defaults to opted-in unless availability is explicitly false
        $omitted = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Omitted Consent Donor',
            'email' => 'omitted.donor@example.com',
            'phone' => '03007778899',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'donor',
            'blood_group' => 'A-',
            'city' => 'Amazai',
        ]);
        $omitted->assertStatus(201)
            ->assertJsonPath('user.public_consent', true)
            ->assertJsonPath('user.availability', true)
            ->assertJsonPath('user.is_available', true)
            ->assertJsonPath('searchable_now', true);
    }

    public function test_donor_signup_requires_blood_group_and_location_and_normalizes_city(): void
    {
        $missingResponse = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Incomplete Donor',
            'email' => 'incomplete@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'donor',
        ]);

        $missingResponse->assertStatus(422)
            ->assertJsonValidationErrors(['blood_group', 'city']);

        $validResponse = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Buner Hero',
            'email' => 'bunerhero@example.com',
            'phone' => '03001234567',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'donor',
            'blood_group' => 'b+',
            'city' => 'nawagai',
            'address' => 'Nawagai, Tehsil Mandanr, Buner',
        ]);

        $validResponse->assertStatus(201)
            ->assertJsonPath('user.blood_group', 'B+')
            ->assertJsonPath('user.city', 'Nawagai')
            ->assertJsonPath('user.district', 'Buner')
            ->assertJsonPath('searchable_now', true);
    }

    public function test_user_can_login_with_valid_credentials(): void
    {
        $user = User::factory()->create([
            'email' => 'user@example.com',
            'password' => bcrypt('secret123'),
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'user@example.com',
            'password' => 'secret123',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure(['user', 'token']);
    }

    public function test_blocked_user_cannot_login(): void
    {
        $user = User::factory()->create([
            'email' => 'blocked@example.com',
            'password' => bcrypt('secret123'),
            'status' => 'blocked',
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'blocked@example.com',
            'password' => 'secret123',
        ]);

        $response->assertStatus(403)
            ->assertJson(['message' => 'This account has been blocked by administrator.']);
    }

    public function test_authenticated_user_can_fetch_profile_and_logout(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;

        $meResponse = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/auth/me');

        $meResponse->assertStatus(200)
            ->assertJson(['id' => $user->id, 'email' => $user->email]);

        $logoutResponse = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/auth/logout');

        $logoutResponse->assertStatus(200)
            ->assertJson(['message' => 'Logged out successfully.']);
    }
}
