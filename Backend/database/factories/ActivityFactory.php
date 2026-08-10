<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Activity;
use App\Models\Goal;
use App\Models\Project;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Activity>
 */
class ActivityFactory extends Factory
{
    protected $model = Activity::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'name' => fake()->sentence(),
            'description' => fake()->paragraph(),
            'status' => fake()->randomElement(['pending', 'in_progress', 'completed', 'blocked', 'cancelled']),
            'progress' => fake()->numberBetween(0, 100),
            'start_date' => fake()->dateTimeBetween('-1 month', '+1 month'),
            'end_date' => fake()->dateTimeBetween('+1 month', '+3 months'),
            'depends_on' => null,
            'responsible_id' => null,
        ];
    }

    /**
     * goal_id is mandatory (cahier des charges hierarchy: an Activity always
     * belongs to exactly one Goal) but almost none of this suite's ~30
     * pre-existing test files ever create one explicitly. Auto-creating a
     * matching Goal here — in afterMaking(), which runs once project_id is
     * already resolved to a concrete id, whether left as the default or
     * explicitly overridden by the caller — keeps every one of them working
     * unmodified, with the goal's own project_id always consistent with
     * the activity's (never a mismatched, randomly-generated one).
     */
    public function configure(): static
    {
        return $this->afterMaking(function (Activity $activity) {
            if (!$activity->goal_id) {
                $activity->goal_id = Goal::factory()->create(['project_id' => $activity->project_id])->id;
            }
        });
    }
}
