<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The product story is part of the interface: sign-in and the dashboard should
 * make clear that OpenGRC is a compliance, testing and verification engine.
 */
class InterfaceStoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('app'));
    }

    #[Test]
    public function the_public_root_shows_the_engine_story_to_guests(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee(__('story.hero.title'))
            ->assertSee(__('story.pillars.compliance.summary'))
            ->assertSee(__('story.pillars.testing.summary'))
            ->assertSee(__('story.pillars.verification.summary'));
    }

    #[Test]
    public function the_sign_in_page_carries_the_engine_story(): void
    {
        $this->get('/app/login')
            ->assertOk()
            ->assertSee(__('story.login.subheading'));
    }

    #[Test]
    public function the_dashboard_names_compliance_testing_and_verification(): void
    {
        $editor = User::factory()->create(['role' => UserRole::Editor]);

        $this->actingAs($editor)
            ->followingRedirects()
            ->get('/app')
            ->assertOk()
            ->assertSee(__('story.hero.title'))
            ->assertSee(__('story.pillars.compliance.summary'))
            ->assertSee(__('story.pillars.testing.summary'))
            ->assertSee(__('story.pillars.verification.summary'))
            ->assertSee(__('story.pillars.compliance.action'))
            ->assertSee(__('story.pillars.testing.action'))
            ->assertSee(__('story.pillars.verification.action'))
            ->assertSee(__('story.first_run.title'));
    }
}
