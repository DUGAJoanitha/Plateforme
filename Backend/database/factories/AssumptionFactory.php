<?php

namespace Database\Factories;

use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

class AssumptionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'goal_id' => null,
            'owner_id' => null,
            'description' => $this->faker->sentence(),
            'status' => 'valid',
            'contingency_plan' => $this->faker->paragraph(),
        ];
    }
}
