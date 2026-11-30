<?php

namespace Database\Factories;

use App\Models\Application;
use App\Models\ApplicationDocSend;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApplicationDocSend>
 */
class ApplicationDocSendFactory extends Factory
{
    protected $model = ApplicationDocSend::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'application_id' => Application::factory(),
            'apply_attempt_id' => null,
            'listing_title' => fake()->jobTitle(),
            'company' => fake()->company(),
            'site' => 'azubiyo',
            'sent_at' => now(),
            'cv_disk' => 'local',
            'cv_path' => null,
            'cv_size' => null,
            'cover_disk' => 'local',
            'cover_path' => null,
            'cover_size' => null,
        ];
    }
}
