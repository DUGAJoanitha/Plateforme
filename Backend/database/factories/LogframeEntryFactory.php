<?php

namespace Database\Factories;

use App\Models\LogframeEntry;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

class LogframeEntryFactory extends Factory
{
    protected $model = LogframeEntry::class;

    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'goal_id' => null,
            'kpi_id' => null,
            'level' => $this->faker->randomElement(LogframeEntry::LEVELS),
            'means_of_verification' => $this->faker->sentence(),
            'assumptions' => $this->faker->sentence(),
        ];
    }
}
