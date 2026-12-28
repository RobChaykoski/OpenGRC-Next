<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Resources\DataRequestResponseResource;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\DataRequestResponse;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Kirschbaum\Commentions\Config;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CommentionsUpgradeTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_livewire_four_component_alias_renders_and_saves_a_comment(): void
    {
        $user = User::factory()->create(['role' => UserRole::Editor]);
        $response = DataRequestResponse::factory()->create();

        $this->actingAs($user);

        Livewire::test('commentions.comments', [
            'record' => $response,
            'mentionables' => User::query()->get(),
        ])
            ->set('commentBody', 'Approved for publication')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('comments', [
            'commentable_type' => $response->getMorphClass(),
            'commentable_id' => $response->getKey(),
            'author_id' => $user->getKey(),
            'body' => 'Approved for publication',
        ]);
    }

    #[Test]
    public function the_data_request_response_edit_form_renders_the_comment_editor(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);

        $editor = User::factory()->create(['role' => UserRole::Editor]);
        $response = DataRequestResponse::factory()->create(['requestee_id' => $editor->id]);

        $this->actingAs($editor)
            ->get(DataRequestResponseResource::getUrl('edit', ['record' => $response]))
            ->assertOk()
            ->assertSee('Comments');
    }

    #[Test]
    public function the_new_toolbar_configuration_is_applied(): void
    {
        $this->assertSame([
            ['bold', 'italic', 'underline'],
            ['bulletList', 'orderedList'],
            ['link'],
        ], Config::normalizeToolbarButtons(
            config('commentions.toolbar.buttons')
        ));

        $this->assertTrue(config('commentions.toolbar.enabled'));
        $this->assertTrue(config('commentions.reactions.enabled'));
    }
}
