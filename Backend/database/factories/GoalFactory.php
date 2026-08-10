<?php

namespace Database\Factories;

use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

class GoalFactory extends Factory
{
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'goal_group_id' => null,
            'owner_id' => null,
            'title' => $this->faker->sentence(4),
            'description' => $this->faker->paragraph(),
            'status' => 'not_started',
            'due_date' => now()->addMonths(2)->toDateString(),
        ];
    }
}
