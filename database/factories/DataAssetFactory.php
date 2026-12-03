<?php

namespace Database\Factories;

use App\Enums\DataExposure;
use App\Models\DataAsset;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DataAsset>
 */
class DataAssetFactory extends Factory
{
    protected $model = DataAsset::class;

    public function definition(): array
    {
        return [
            'code' => 'DA-'.fake()->unique()->numerify('####'),
            'name' => fake()->words(3, true),
            'description' => fake()->sentence(),
            'sensitivity' => fake()->numberBetween(1, 5),
            'record_count' => fake()->numberBetween(100, 500000),
            'data_types' => ['pii'],
            'exposure' => DataExposure::RESTRICTED,
            'jurisdictions' => ['CA'],
            'regulatory_regimes' => ['pipeda'],
            'business_criticality' => fake()->numberBetween(1, 5),
            'is_active' => true,
        ];
    }
}
