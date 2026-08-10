<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\KPI;
use App\Models\Project;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\KPI>
 */
class KPIFactory extends Factory
{
    protected $model = KPI::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'type' => 'project',
            'name' => fake()->words(3, true),
            'description' => fake()->sentence(),
            'target_value' => fake()->randomFloat(2, 100, 1000),
            'current_value' => fake()->randomFloat(2, 0, 100),
            'baseline' => 0,
            'unit' => fake()->randomElement(['percentage', 'count', 'amount']),
            'frequency' => fake()->randomElement(['daily', 'weekly', 'monthly', 'quarterly', 'yearly']),
        ];
    }

    /**
     * A financial KPI whose target/current/unit are meant to be derived from
     * Finance data (see KPI::syncFromBudget()) — callers typically overwrite
     * these with real BudgetLine/Project figures right after, this state just
     * marks the type and gives sane FCFA-flavoured defaults.
     */
    public function financial(): static
    {
        return $this->state(fn () => [
            'type' => 'financial',
            'unit' => 'FCFA',
        ]);
    }

    /**
     * An activity KPI whose target/current/unit are meant to be derived from
     * the linked Goal's activities (see KPI::syncFromActivities()) — callers
     * typically overwrite these right after via that method, this state just
     * marks the type and gives sane defaults.
     */
    public function activityType(): static
    {
        return $this->state(fn () => [
            'type' => 'activity',
            'unit' => 'activités',
        ]);
    }
}
