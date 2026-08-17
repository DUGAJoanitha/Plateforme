<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class CommentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'activity_id' => null,
            'author_id' => User::factory(),
            'content' => fake()->sentence(),
        ];
    }
}
