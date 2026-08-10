<?php

namespace Database\Factories;

use App\Models\FieldForm;
use App\Models\FieldSubmission;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\FieldSubmission>
 */
class FieldSubmissionFactory extends Factory
{
    protected $model = FieldSubmission::class;

    public function definition(): array
    {
        return [
            'form_id' => FieldForm::factory(),
            'agent_id' => User::factory(),
            'activity_id' => null,
            'data_json' => ['answers' => []],
            'gps_lat' => fake()->latitude(5, 11),
            'gps_lng' => fake()->longitude(-1, 2),
            'status' => 'pending',
        ];
    }
}
