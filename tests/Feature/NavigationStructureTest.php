<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The sidebar is the product's map of the GRC programme. If a register drifts
 * back to the top level or a group becomes an undifferentiated list, the user
 * loses the chain: governance, risk, compliance, assurance, registers.
 */
class NavigationStructureTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_app_panel_is_grouped_by_grc_domain_in_a_stable_order(): void
    {
        $navigation = $this->navigationFor('app', UserRole::Admin);

        $this->assertSame([
            'My work',
            'Governance',
            'Risk',
            'Compliance',
            'Assurance',
            'Registers',
            'Access',
            'Exposure',
        ], array_keys(array_filter($navigation, fn (string $group): bool => $group !== '', ARRAY_FILTER_USE_KEY)));

        $this->assertSame(['Dashboard', 'Administration'], $navigation['']);
        $this->assertSame([
            'My tasks',
            'My policies',
            'My attestations',
            'My approvals',
            'Approval requests',
        ], $navigation['My work']);
        $this->assertSame([
            'Estate and access',
            'API conversations',
            'Programs',
            'Policies',
            'Policy gaps',
            'Exceptions',
            'Document templates',
            'Guidance & advisories',
            'Regulatory changes',
            'Trust center',
        ], $navigation['Governance']);
        $this->assertSame([
            'Risk register',
            'Findings',
            'Remediation tasks',
            'Vendor management',
        ], $navigation['Risk']);
        $this->assertSame([
            'Practices',
            'Frameworks',
            'Controls',
            'How we meet it',
            'What applies to us',
            'Assurance matrix',
            'Framework mappings',
            'Audits',
            'Compliance assistant',
        ], $navigation['Compliance']);
        $this->assertSame([
            'Evidence',
            'Detection efficacy',
            'Beyond baseline',
            'Checklists',
            'Exercises',
            'Assurance reports',
            'Executive assurance',
        ], $navigation['Assurance']);
        $this->assertSame([
            'Assets',
            'Applications',
            'Data assets',
            'Data flows',
            'Software inventory',
            'AI systems',
            'Service accounts & keys',
            'Privacy requests',
        ], $navigation['Registers']);
        $this->assertSame([
            'Overview',
            'Protected resources',
            'Access policies',
            'Access grants',
            'Access reviews',
            'Secret checkouts',
            'OpenBao checkouts',
        ], $navigation['Access']);
        $this->assertSame([
            'SQL compliance',
            'Data governance report',
            'Data exposure',
            'Asset coverage',
            'Detection quality',
            'Network posture',
            'Discovery scans',
            'Discovery findings',
        ], $navigation['Exposure']);
    }

    #[Test]
    public function every_visible_app_group_stays_small_enough_to_scan(): void
    {
        $navigation = $this->navigationFor('app', UserRole::Editor);

        foreach ($navigation as $group => $items) {
            if ($group === '') {
                // The ungrouped group holds only the Dashboard and admin links.
                $this->assertLessThanOrEqual(2, count($items));

                continue;
            }

            $this->assertNotEmpty($items, "The {$group} group is empty.");
            $this->assertLessThanOrEqual(9, count($items), "The {$group} group grew too large to scan.");
        }
    }

    #[Test]
    public function administration_and_trust_center_are_not_advertised_to_non_admins(): void
    {
        $editor = $this->navigationFor('app', UserRole::Editor);
        $viewer = $this->navigationFor('app', UserRole::Viewer);
        $admin = $this->navigationFor('app', UserRole::Admin);

        foreach ([$editor, $viewer] as $navigation) {
            $this->assertSame(['Dashboard'], $navigation['']);
            $this->assertArrayNotHasKey('Trust center', $navigation['Governance']);
            $this->assertContains('Risk register', $navigation['Risk']);
        }

        $this->assertSame(['Dashboard', 'Administration'], $admin['']);
        $this->assertContains('Trust center', $admin['Governance']);
    }

    #[Test]
    public function the_rendered_sidebar_shows_the_grc_groups_by_role(): void
    {
        $this->withoutMiddleware(RequireTwoFactorAuthentication::class);

        foreach (['admin', 'editor', 'viewer'] as $role) {
            $user = User::factory()->create(['role' => UserRole::from($role)]);
            app()->forgetInstance(NavigationManager::class);
            Filament::setCurrentPanel(Filament::getPanel('app'));

            $response = $this->actingAs($user)->followingRedirects()->get('/app');

            $response->assertOk();
            $response->assertSee('My work');
            $response->assertSee('Governance');
            $response->assertSee('Risk register');
            $response->assertSee('Compliance');
            $response->assertSee('Assurance');
            $response->assertSee('Registers');
            $response->assertSee('Access');
            $response->assertSee('Exposure');
            $response->assertDontSee('Vendor Management');

            if ($role === 'admin') {
                $response->assertSee('Administration');
                $response->assertSee('Trust center');
                $response->assertSee('Vendor management');
            } else {
                $response->assertDontSee('Administration');
                $response->assertDontSee('Trust center');
            }
        }
    }

    #[Test]
    public function the_admin_panel_uses_sentence_case_and_groups_its_tools(): void
    {
        $navigation = $this->navigationFor('admin', UserRole::Admin);

        $this->assertSame([
            'Settings',
            'System',
            'People',
            'Framework data',
            'Evidence',
            'DLP',
            'Operations',
            'Data manager',
        ], array_keys(array_filter($navigation, fn (string $group): bool => $group !== '', ARRAY_FILTER_USE_KEY)));

        $this->assertSame(['Back to OpenGRC'], $navigation[''] ?? []);
        $this->assertContains('Mail templates', $navigation['Settings']);
        $this->assertContains('Vendor portal', $navigation['Settings']);
        $this->assertContains('Trust center', $navigation['Settings']);
        $this->assertContains('Risk settings', $navigation['Settings']);
        $this->assertContains('Vendor users', $navigation['People']);
        $this->assertContains('Taxonomy types', $navigation['Framework data']);
        $this->assertContains('Activity log', $navigation['Operations']);
        $this->assertContains('API documentation', $navigation['Operations']);
        $this->assertContains('Queue monitor', $navigation['Operations']);
    }

    #[Test]
    public function the_navigation_groups_are_translated_in_every_locale(): void
    {
        $groups = ['my_work', 'governance', 'risk', 'compliance', 'assurance', 'registers', 'access', 'exposure'];

        foreach (['en', 'es', 'fr', 'hr'] as $locale) {
            $translations = require lang_path("{$locale}/navigation.php");

            foreach ($groups as $group) {
                $this->assertNotEmpty(
                    $translations['groups'][$group] ?? null,
                    "Missing navigation group [{$group}] for {$locale}."
                );
            }
        }
    }

    /**
     * @return array<string, list<string>>
     */
    private function navigationFor(string $panelId, UserRole $role): array
    {
        $user = User::factory()->create(['role' => $role]);
        $this->actingAs($user);
        app()->forgetInstance(NavigationManager::class);
        Filament::setCurrentPanel(Filament::getPanel($panelId));

        $navigation = [];

        foreach (Filament::getPanel($panelId)->getNavigation() as $group) {
            $label = $group instanceof NavigationGroup ? ($group->getLabel() ?? '') : '';
            $items = $group instanceof NavigationGroup ? collect($group->getItems()) : collect();
            $navigation[$label] = $items
                ->map(fn ($item): string => (string) $item->getLabel())
                ->values()
                ->all();
        }

        return $navigation;
    }
}
