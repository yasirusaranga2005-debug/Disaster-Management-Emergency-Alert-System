<link rel="stylesheet" href="{{ asset('dmeas-alerts.css') }}">
<a id="la-bell" href="{{ route('alerts.index') }}" aria-label="Local alerts"
   data-endpoint="{{ route('alerts.updates') }}" data-viewer="{{ $dmUser->getKey() }}"
   data-dashboard="{{ request()->routeIs('dashboard') ? 'yes' : 'no' }}">
    <svg aria-hidden="true" width="23" height="23" viewBox="0 0 24 24" fill="none"
         stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
        <path d="M18 9a6 6 0 0 0-12 0c0 6-2 6-2 8h16c0-2-2-2-2-8M10 21h4"/>
    </svg>
    <b hidden></b>
</a>
<script src="{{ asset('dmeas-alerts.js') }}" defer></script>
@include('alerts.push-reminder')
