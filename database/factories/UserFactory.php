<?php

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'password_set_at' => now(),
            'remember_token' => Str::random(10),
            'role' => UserRole::Agent,
            'location_id' => Location::factory(),
        ];
    }

    /**
     * Indicate that the user is an agent in an office.
     */
    public function agent(): static
    {
        return $this->state(fn (array $attributes): array => [
            'role' => UserRole::Agent,
        ]);
    }

    /**
     * Indicate that the user runs one office.
     */
    public function officeManager(): static
    {
        return $this->state(fn (array $attributes): array => [
            'role' => UserRole::OfficeManager,
        ]);
    }

    /**
     * Indicate that the user is an office manager.
     *
     * Kept so existing call sites that say `admin()` still build an office manager.
     */
    public function admin(): static
    {
        return $this->officeManager();
    }

    /**
     * Indicate that the user is a firm-wide read-only broker.
     */
    public function broker(): static
    {
        return $this->state(fn (array $attributes): array => [
            'role' => UserRole::Broker,
            'location_id' => null,
        ]);
    }

    /**
     * Indicate that the user is a firm-wide super administrator.
     */
    public function superAdmin(): static
    {
        return $this->state(fn (array $attributes): array => [
            'role' => UserRole::SuperAdmin,
            'location_id' => null,
        ]);
    }

    /**
     * Indicate that the user cannot sign in.
     */
    public function deactivated(): static
    {
        return $this->state(fn (array $attributes): array => [
            'deactivated_at' => now(),
        ]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Skip this agent when intake leads are routed.
     */
    public function paused(): static
    {
        return $this->state(fn (): array => [
            'routing_paused' => true,
        ]);
    }

    /**
     * Indicate that the user has not chosen a password yet.
     */
    public function withoutChosenPassword(): static
    {
        return $this->state(fn (array $attributes): array => [
            'password' => Str::password(),
            'password_set_at' => null,
        ]);
    }
}
