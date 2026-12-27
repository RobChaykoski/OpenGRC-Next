<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8"/>

    <meta name="application-name" content="{{ config('app.name') }}"/>
    <meta name="csrf-token" content="{{ csrf_token() }}"/>
    <meta name="viewport" content="width=device-width, initial-scale=1"/>
    @include('partials.brand-font')

    <title>{{ config('app.name') }} — {{ __('story.tagline') }}</title>

    <style>
        [x-cloak] {
            display: none !important;
        }
    </style>

    @filamentStyles
    @vite('resources/css/app.css')
</head>

<body class="min-h-screen bg-gray-50 text-gray-900 antialiased dark:bg-gray-950 dark:text-gray-100">
<main class="mx-auto flex min-h-screen max-w-6xl flex-col justify-center px-6 py-12">
    <header class="flex flex-col gap-6 sm:flex-row sm:items-center sm:justify-between">
        <div class="flex items-center gap-4">
            <img src="{{ asset('/img/logo.png') }}" width="64" height="64" alt="OpenGRC" class="h-14 w-auto">
            <div>
                <p class="text-lg font-semibold tracking-tight" style="font-family: 'Bruno Ace SC', sans-serif;">OpenGRC</p>
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('story.hero.eyebrow') }}</p>
            </div>
        </div>
        <a href="/app" class="inline-flex items-center justify-center rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-500 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:ring-offset-2">
            {{ __('story.hero.primary_action') }}
        </a>
    </header>

    <section class="mt-16 max-w-4xl">
        <p class="text-xs font-semibold uppercase tracking-widest text-primary-600 dark:text-primary-400">
            {{ __('story.hero.eyebrow') }}
        </p>
        <h1 class="mt-3 text-4xl font-semibold tracking-tight text-gray-950 sm:text-5xl dark:text-white">
            {{ __('story.hero.title') }}
        </h1>
        <p class="mt-6 max-w-3xl text-lg leading-8 text-gray-600 dark:text-gray-300">
            {{ __('story.hero.lead') }}
        </p>
    </section>

    <section class="mt-12 grid gap-5 md:grid-cols-3" aria-label="{{ __('story.hero.eyebrow') }}">
        @foreach ([
            'compliance' => 'heroicon-o-clipboard-document-check',
            'testing' => 'heroicon-o-beaker',
            'verification' => 'heroicon-o-shield-check',
        ] as $key => $icon)
            <article class="rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                <div class="flex items-center gap-3">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-gray-100 text-primary-600 dark:bg-gray-800 dark:text-primary-400">
                        <x-filament::icon :icon="$icon" class="h-5 w-5" aria-hidden="true" />
                    </span>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">
                        {{ __('story.pillars.'.$key.'.label') }}
                    </h2>
                </div>
                <p class="mt-4 text-sm font-medium text-gray-800 dark:text-gray-200">
                    {{ __('story.pillars.'.$key.'.summary') }}
                </p>
                <p class="mt-2 text-sm leading-6 text-gray-600 dark:text-gray-300">
                    {{ __('story.pillars.'.$key.'.body') }}
                </p>
            </article>
        @endforeach
    </section>

    <section class="mt-12 max-w-4xl border-t border-gray-200 pt-6 dark:border-gray-800">
        <p class="text-sm leading-6 text-gray-600 dark:text-gray-300">
            {{ __('story.hero.closing') }}
        </p>
    </section>
</main>

@livewire('notifications')

@filamentScripts
@vite('resources/js/app.js')
</body>
</html>
