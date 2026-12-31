<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => (string) Str::uuid(),
            'email' => fake()->unique()->safeEmail(),
            'display_name' => fake()->name(),
            'password_hash' => static::$password ??= Hash::make('password'),
            'role' => 'agent',
            'ethics_clearance' => false,
            'status' => 'active',
        ];
    }

    public function admin(): static
    {
        return $this->state(fn (): array => [
            'role' => 'tenant_admin',
            'ethics_clearance' => false,
        ]);
    }

    public function supervisor(): static
    {
        return $this->state(fn (): array => [
            'role' => 'supervisor',
            'ethics_clearance' => false,
        ]);
    }

    public function agent(): static
    {
        return $this->state(fn (): array => [
            'role' => 'agent',
            'ethics_clearance' => false,
        ]);
    }

    public function ethicsOfficer(): static
    {
        return $this->state(fn (): array => [
            'role' => 'ethics_officer',
            'ethics_clearance' => true,
        ]);
    }
}
