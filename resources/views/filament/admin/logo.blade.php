<img class="-mt-3 me-3 w-11 " src="{{ asset('img/logo-128-128.png') }}" alt="Logo">
<div class="flex flex-col">
    <a class="fi-logo flex text-2xl font-bold leading-5 tracking-tight text-gray-950 dark:text-white"
       href="{{route('filament.app.pages.dashboard')}}">
        SWOCTS · {{ setting('general.name') }}
    </a>
    <span class="ms-3 mt-1 text-[10px] font-medium uppercase tracking-wide text-gray-500 dark:text-gray-300">
        {{ __('story.tagline') }}
    </span>
</div>
