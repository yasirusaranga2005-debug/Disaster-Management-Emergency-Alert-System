@php
    $liveUser = request()->user();
    $liveCanConnect = \App\Services\LiveUpdates::enabled()
        && in_array(request()->getHost(), ['127.0.0.1', 'localhost'], true)
        && in_array(request()->ip(), ['127.0.0.1', '::1'], true);
@endphp
@if($liveUser?->active && $liveUser->hasVerifiedEmail() && isset(\App\Services\PrivateLive::ROLES[$liveUser->role?->code]))
    @if(request()->routeIs('dashboard') && !in_array(request()->query('panel'), ['staff', 'invite'], true))
        @include('live-cards', ['user' => $liveUser])
    @endif
    <script id="dmeas-live" src="{{ asset('dmeas-live.js') }}" defer
        data-channel="private-{{ \App\Services\PrivateLive::nameFor((int)$liveUser->getKey(),$liveUser->role->code) }}"
        @if($liveCanConnect)
        data-key="{{ config('broadcasting.connections.reverb.key') }}"
        data-port="{{ (int)config('broadcasting.connections.reverb.options.port') }}"
        data-csrf="{{ csrf_token() }}"
        @endif
    ></script>
@endif
