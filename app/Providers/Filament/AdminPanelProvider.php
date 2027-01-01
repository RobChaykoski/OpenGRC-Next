<?php

namespace App\Providers\Filament;

use App\Filament\Admin\Pages\Settings\AiSettings;
use App\Filament\Admin\Pages\Settings\AuthenticationSettings;
use App\Filament\Admin\Pages\Settings\MailSettings;
use App\Filament\Admin\Pages\Settings\ReportSettings;
use App\Filament\Admin\Pages\Settings\SecuritySettings;
use App\Filament\Admin\Pages\Settings\Settings;
use App\Filament\Admin\Pages\Settings\StorageSettings;
use App\Filament\Admin\Pages\Settings\TrustCenterSettings;
use App\Filament\Admin\Pages\Settings\VendorPortalSettings;
use App\Filament\Auth\TwoFactorChallenge;
use App\Filament\Pages\Auth\MyProfile;
use App\Http\Middleware\AuthenticateAdminPanel;
use App\Http\Middleware\EnforceAccessRules;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use DB;
use Exception;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Jeffgreco13\FilamentBreezy\BreezyCore;
use MangoldSecurity\FilamentSettings\SettingsPlugin;
use Modules\DataManager\Filament\DataManagerPlugin;

class AdminPanelProvider extends PanelProvider
{
    private function getSessionTimeout(): int
    {
        try {
            // Check if database is connected
            DB::connection()->getPdo();

            return setting('security.session_timeout', 15);
        } catch (Exception $e) {
            // Return default value if database is not available
            return 15;
        }
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('admin')
            ->path('admin')
            ->loginRouteSlug('login')
            ->colors([
                'primary' => Color::Slate,
            ])
            ->brandName(name: 'SWOCTS · OpenGRC Admin')
            ->viteTheme('resources/css/filament/app/theme.css')
            ->brandLogo(fn () => view('filament.admin.logo'))
            ->brandLogoHeight('auto')
            ->globalSearch(true)
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
            ->readOnlyRelationManagersOnResourceViewPagesByDefault(false)
            ->sidebarCollapsibleOnDesktop()
            ->navigationGroups([
                'Settings' => NavigationGroup::make('Settings')->label(__('navigation.groups.settings')),
                'System' => NavigationGroup::make('System')->label(__('navigation.groups.system')),
                'People' => NavigationGroup::make('People')->label(__('navigation.groups.people')),
                'Framework data' => NavigationGroup::make('Framework data')->label(__('navigation.groups.framework_data')),
                'Evidence' => NavigationGroup::make('Evidence')->label(__('navigation.groups.evidence')),
                'DLP' => NavigationGroup::make('DLP')->label(__('navigation.groups.dlp')),
                'Operations' => NavigationGroup::make('Operations')->label(__('navigation.groups.operations')),
                'Data Manager' => NavigationGroup::make('Data Manager')->label(__('navigation.groups.data_manager')),
            ])
            // No SPA here: the "Back to OpenGRC" link crosses into the app
            // panel, and SPA navigation does not hand off cleanly between panels.
            ->discoverResources(in: app_path('Filament/Admin/Resources'), for: 'App\\Filament\\Admin\\Resources')
            ->discoverPages(in: app_path('Filament/Admin/Pages'), for: 'App\\Filament\\Admin\\Pages')
            ->discoverWidgets(in: app_path('Filament/Admin/Widgets'), for: 'App\\Filament\\Admin\\Widgets')
            ->pages([])
            ->widgets([
                AccountWidget::class,
                FilamentInfoWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                EnforceAccessRules::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authGuard('web')
            ->authMiddleware([
                AuthenticateAdminPanel::class,
                RequireTwoFactorAuthentication::class,
            ])
            ->plugins([
                BreezyCore::make()
                    ->myProfile(
                        shouldRegisterUserMenu: true,
                        shouldRegisterNavigation: false,
                        hasAvatars: false,
                        slug: 'me',
                        navigationGroup: 'Settings',
                    )
                    ->customMyProfilePage(MyProfile::class)
                    ->enableTwoFactorAuthentication(
                        force: false,
                        action: TwoFactorChallenge::class,
                        scopeToPanel: false,
                    ),
                SettingsPlugin::make()
                    ->pages([
                        Settings::class,
                        StorageSettings::class,
                        MailSettings::class,
                        AiSettings::class,
                        ReportSettings::class,
                        SecuritySettings::class,
                        AuthenticationSettings::class,
                        VendorPortalSettings::class,
                        TrustCenterSettings::class,
                    ]),
                DataManagerPlugin::make(),
            ])
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => Blade::render("@livewire('multi-window-inactivity-guard')")
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('components.session-expiration-handler')
            )
            ->renderHook(
                PanelsRenderHook::STYLES_AFTER,
                fn (): string => '<link rel="stylesheet" href="'.e(asset('css/swocts-auth.css')).'">'
            )
            ->renderHook(
                PanelsRenderHook::SIMPLE_PAGE_START,
                fn (): string => view('components.swocts.login-brand')->render()
            )
            ->navigationItems([
                NavigationItem::make('Back to OpenGRC')
                    ->url('/app', shouldOpenInNewTab: false)
                    ->icon('heroicon-o-arrow-left'),
            ]);
    }
}
