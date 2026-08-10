<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Organisation;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Organisation>
 */
class OrganisationFactory extends Factory
{
    protected $model = Organisation::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->company(),
            'type' => fake()->randomElement(['NGO', 'Government', 'Private', 'International']),
            'country' => fake()->country(),
            // The model casts settings_json as 'json' (decode-on-read), so this
            // must be a plain array — json_encode()'ing it here would double-encode
            // it (the model re-encodes on save), making $org->settings_json come
            // back as a raw JSON *string* instead of an array everywhere it's read.
            'settings_json' => ['theme' => 'light'],
            // Factory organisations are ready to use out of the box in tests;
            // the onboarding-pending flow is opted into explicitly where tested.
            'onboarding_completed_at' => now(),
        ];
    }
}
