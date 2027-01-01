<?php

namespace App\Providers;

use App\Listeners\ExtendAuthentikSocialite;
use App\Listeners\LogFailedLogin;
use App\Listeners\LogSuccessfulLogin;
use App\Listeners\LogSuccessfulLogout;
use App\Listeners\RecordApiConversationEvent;
use App\Listeners\RecordFailedLoginRisk;
use App\Listeners\RecordMigrationChecksums;
use App\Listeners\SendCommentMentionNotification;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\Event;
use Kirschbaum\Commentions\Events\UserWasMentionedEvent;
use SocialiteProviders\Auth0\Auth0ExtendSocialite;
use SocialiteProviders\Azure\AzureExtendSocialite;
use SocialiteProviders\Google\GoogleExtendSocialite;
use SocialiteProviders\Manager\SocialiteWasCalled;
use SocialiteProviders\Okta\OktaExtendSocialite;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event to listener mappings for the application.
     *
     * @var array<class-string, array<int, class-string>>
     */
    protected $listen = [
        Registered::class => [
            SendEmailVerificationNotification::class,
        ],
        SocialiteWasCalled::class => [
            OktaExtendSocialite::class.'@handle',
            AzureExtendSocialite::class.'@handle',
            GoogleExtendSocialite::class.'@handle',
            Auth0ExtendSocialite::class.'@handle',
            ExtendAuthentikSocialite::class.'@handle',
        ],
        Login::class => [
            LogSuccessfulLogin::class,
        ],
        Logout::class => [
            LogSuccessfulLogout::class,
        ],
        Failed::class => [
            LogFailedLogin::class,
            RecordFailedLoginRisk::class,
        ],
        UserWasMentionedEvent::class => [
            SendCommentMentionNotification::class,
        ],
        MigrationsEnded::class => [
            RecordMigrationChecksums::class,
        ],
        RequestSending::class => [
            RecordApiConversationEvent::class.'@requestSent',
        ],
        ResponseReceived::class => [
            RecordApiConversationEvent::class.'@responseReceived',
        ],
        ConnectionFailed::class => [
            RecordApiConversationEvent::class.'@connectionFailed',
        ],
    ];

    /**
     * Register any events for your application.
     */
    public function boot(): void
    {
        //
    }

    /**
     * Determine if events and listeners should be automatically discovered.
     */
    public function shouldDiscoverEvents(): bool
    {
        return false;
    }
}
