<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use DutchCodingCompany\FilamentSocialite\Models\SocialiteUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SocialiteUserLinkTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_provider_link_has_a_cascading_user_foreign_key(): void
    {
        $foreignKeys = Schema::getForeignKeys('socialite_users');

        $userKey = collect($foreignKeys)->first(
            fn (array $key): bool => in_array('user_id', $key['columns'] ?? [], true)
                && ($key['foreign_table'] ?? null) === 'users'
        );

        $this->assertNotNull($userKey, 'socialite_users.user_id must reference users.id.');
        $this->assertSame('cascade', $userKey['on_delete'] ?? null);
    }

    #[Test]
    public function a_soft_deleted_user_loses_the_provider_link(): void
    {
        $user = User::factory()->create();

        SocialiteUser::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'authentik',
            'provider_id' => 'sub-soft-delete',
        ]);

        $user->delete();

        $this->assertDatabaseMissing('socialite_users', [
            'user_id' => $user->getKey(),
        ]);
    }

    #[Test]
    public function the_database_cascades_a_hard_delete(): void
    {
        $user = User::factory()->create();

        SocialiteUser::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'authentik',
            'provider_id' => 'sub-hard-delete',
        ]);

        // Bypass the model event so this exercises the foreign key itself.
        DB::table('users')->where('id', $user->getKey())->delete();

        $this->assertDatabaseMissing('socialite_users', [
            'user_id' => $user->getKey(),
        ]);
    }
}
