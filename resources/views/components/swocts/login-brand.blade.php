@php
    $homepage = app(\App\Services\Estate\HomepageCatalog::class)->summary();
    $portalUrl = (string) (config('services.homepage.portal_url') ?: 'https://homepage.swocts.com');
@endphp

<div class="swocts-login-brand">
    <div class="swocts-login-brand__top">
        <div class="swocts-login-brand__mark" aria-hidden="true">S</div>
        <div>
            <p class="swocts-login-brand__name">SWOCTS</p>
            <p class="swocts-login-brand__tagline">{{ __('swocts.auth.tagline') }}</p>
        </div>
    </div>

    @if (($homepage['configured'] ?? false) && ($homepage['reachable'] ?? false))
        <div class="swocts-login-brand__stats">
            <span>{{ __('swocts.auth.homepage_categories', ['count' => $homepage['categories'] ?? 0]) }}</span>
            <span>{{ __('swocts.auth.homepage_services', ['count' => $homepage['services'] ?? 0]) }}</span>
            <span>{{ __('swocts.auth.homepage_links', ['count' => $homepage['links'] ?? 0]) }}</span>
        </div>
    @endif

    <a href="{{ $portalUrl }}" target="_blank" rel="noopener noreferrer" class="swocts-login-brand__link">
        {{ __('swocts.auth.open_homepage') }} &nearr;
    </a>
</div>
