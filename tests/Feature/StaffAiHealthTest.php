<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use App\Services\Ai\AiHealthProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StaffAiHealthTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function staff_can_read_ai_health_payload(): void
    {
        $this->mock(AiHealthProbe::class, function ($mock): void {
            $mock->shouldReceive('probe')->once()->andReturn([
                'overall' => 'ok',
                'driver' => 'routed',
                'providers' => [
                    [
                        'id' => 'openai',
                        'configured' => true,
                        'ok' => true,
                        'latency_ms' => 12,
                        'error' => null,
                        'key_hint' => 'sk-proj-…SVQA',
                    ],
                ],
                'tasks' => [
                    [
                        'id' => 'analyze_documents',
                        'ready' => true,
                        'chain' => [
                            [
                                'provider' => 'anthropic',
                                'model' => 'claude-sonnet-5-5',
                                'configured' => true,
                                'provider_ok' => true,
                            ],
                        ],
                    ],
                ],
            ]);
        });

        $staff = User::factory()->create(['role' => Role::Staff]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/ai/health')
            ->assertOk()
            ->assertJsonPath('overall', 'ok')
            ->assertJsonPath('driver', 'routed')
            ->assertJsonPath('providers.0.key_hint', 'sk-proj-…SVQA');
    }

    #[Test]
    public function candidate_cannot_read_ai_health(): void
    {
        $user = User::factory()->create(['role' => Role::User]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/ai/health')
            ->assertForbidden();
    }
}
