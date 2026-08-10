<?php

namespace Database\Factories;

use App\Models\FieldForm;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\FieldForm>
 */
class FieldFormFactory extends Factory
{
    protected $model = FieldForm::class;

    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'name' => fake()->words(3, true),
            'description' => fake()->sentence(),
            'schema_json' => ['fields' => []],
            'version' => 1,
        ];
    }
}
