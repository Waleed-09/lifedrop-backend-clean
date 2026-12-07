<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SignupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        if ($this->has('email')) {
            $merge['email'] = strtolower(trim((string) $this->input('email')));
        }

        if ($this->has('blood_group')) {
            $merge['blood_group'] = User::normalizeBloodGroup($this->input('blood_group'));
        }

        if ($this->has('city')) {
            $merge['city'] = User::normalizeCity($this->input('city'));
        }

        if ($this->has('district')) {
            $merge['district'] = User::normalizeCity($this->input('district'));
        }

        if ($this->has('address')) {
            $trimmedAddress = trim((string) $this->input('address'));
            $merge['address'] = $trimmedAddress !== '' ? $trimmedAddress : null;
        }

        if ($this->has('phone')) {
            $cleanPhone = trim((string) $this->input('phone'));
            $merge['phone'] = $cleanPhone !== '' ? $cleanPhone : null;
        }

        if (! empty($merge)) {
            $this->merge($merge);
        }
    }

    public function rules(): array
    {
        $isDonor = $this->input('role') === 'donor';

        return [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'phone' => ['nullable', 'string', 'max:20'],
            'role' => ['required', 'in:donor,recipient,bloodbank'],
            'blood_group' => [
                Rule::requiredIf($isDonor),
                'nullable',
                'in:O+,O-,A+,A-,B+,B-,AB+,AB-',
            ],
            'city' => [
                Rule::requiredIf(fn () => $isDonor && ! $this->filled('address')),
                'nullable',
                'string',
                'max:100',
            ],
            'district' => ['nullable', 'string', 'max:100'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'address' => [
                Rule::requiredIf(fn () => $isDonor && ! $this->filled('city')),
                'nullable',
                'string',
                'max:255',
            ],
            'is_available' => ['sometimes', 'boolean'],
            'public_consent' => ['sometimes', 'boolean'],
        ];
    }
}
