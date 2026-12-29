@if($dmUser->active && $dmUser->hasVerifiedEmail() && in_array($dmCode,['officer','responder','civilian'],true))
    <link rel="stylesheet" href="{{ asset('dmeas-communication.css') }}">
    <a href="{{ route('routing.messages') }}" id="cm-link"
       data-viewer="{{ $dmUser->getKey() }}" data-role="{{ $dmCode }}" data-count="{{ route('routing.messages.unread') }}"
       @if(request()->routeIs('routing.messages')) aria-current="page" @endif>
        <svg width="21" height="21" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" stroke-linecap="round" fill="none" aria-hidden="true">
            <path d="M3 4H21V17H10L4 21V17H3Z M7 9H17 M7 12H14"/>
        </svg>
        <span class="dm-full">{{ $dmCode==='civilian' ? 'Announcements' : 'Messages' }}</span>
        <span class="dm-short">{{ $dmCode==='civilian' ? 'News' : 'Chat' }}</span>
        <b hidden></b>
    </a>
    <script src="{{ asset('dmeas-communication.js') }}" defer></script>
@endif
