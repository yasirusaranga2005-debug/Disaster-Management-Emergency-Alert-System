<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>@yield('title') | DMEAS</title>
    <link rel="stylesheet" href="{{ asset('dmeas-portal.css') }}">
</head>
<body>
<svg xmlns="http://www.w3.org/2000/svg" class="symbols" aria-hidden="true">
    <symbol id="i-next" viewBox="0 0 24 24"><path d="M4 12h16m-7-7 7 7-7 7"/></symbol>
    <symbol id="i-home" viewBox="0 0 24 24"><path d="m3 10 9-7 9 7v11h-6v-7H9v7H3Z"/></symbol>
    <symbol id="i-login" viewBox="0 0 24 24"><path d="M14 3h6v18h-6m-11-9h12m-5-5 5 5-5 5"/></symbol>
    <symbol id="i-mail" viewBox="0 0 24 24"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="m3 6 9 7 9-7"/></symbol>
    <symbol id="i-lock" viewBox="0 0 24 24"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M7 10V7a5 5 0 0 1 10 0v3m-5 5v2"/></symbol>
    <symbol id="i-person" viewBox="0 0 24 24"><circle cx="12" cy="7" r="4"/><path d="M4 21a8 7 0 0 1 16 0"/></symbol>
    <symbol id="i-phone" viewBox="0 0 24 24"><path d="M5 3h3l2 5-3 2q2 5 7 7l2-3 5 2v3q0 2-3 2C11 21 3 13 3 6q0-3 2-3Z"/></symbol>
    <symbol id="i-eye" viewBox="0 0 24 24"><path d="M2 12q10-15 20 0-10 15-20 0Z"/><circle cx="12" cy="12" r="3"/></symbol>
    <symbol id="i-pin" viewBox="0 0 24 24"><path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.7"/></symbol>
    <symbol id="i-check" viewBox="0 0 24 24"><path d="m4 12 5 5L20 6"/></symbol>
</svg>
<a class="skip" href="#content">Skip to content</a>
<header>
    <div class="wrap top">
        <a href="{{ url('/') }}" class="brand" aria-label="DMEAS home">
            <svg width="39" height="39" viewBox="0 0 40 40" aria-hidden="true" fill="none"
                 stroke="currentColor" stroke-width="2.3" stroke-linecap="round">
                <path d="M9 4a16 16 0 0 0 0 23 M31 4a16 16 0 0 1 0 23
                    M13 9a9 9 0 0 0 0 13 M27 9a9 9 0 0 1 0 13 M13 36l7-20 7 20 M16 30h8"/>
                <circle cx="20" cy="15.5" r="4" fill="#ffbf56" stroke="none"/>
            </svg>
            <strong>DMEAS</strong>
            <span>Disaster Management and<br>Emergency Alert System</span>
        </a>
        <nav aria-label="Main">
            @hasSection('landing')
                <a class="wide" href="#how">How it works</a>
                <a href="#help">Help</a>
                @auth
                    <a class="nav-btn" href="{{ route('dashboard') }}">Dashboard</a>
                @else
                    <a class="nav-btn" href="{{ route('login') }}">
                        <svg class="icon" aria-hidden="true"><use href="#i-login"/></svg>Sign in
                    </a>
                @endauth
            @else
                <a href="{{ url('/') }}"><svg class="icon" aria-hidden="true"><use href="#i-home"/></svg>Home</a>
                <a href="{{ url('/') }}#help">Help</a>
            @endif
        </nav>
    </div>
</header>
@hasSection('landing')
    <main id="content" tabindex="-1">@yield('landing')</main>
@else
    <main id="content" class="access wrap" tabindex="-1">
        <div class="sheet @yield('variant')">
            <aside class="scene" aria-label="About this service">
                <div>
                    <strong>@yield('caption')</strong>
                    <p>@yield('context')</p>
                </div>
            </aside>
            <div class="form-box">
                <h1>@yield('title')</h1>
                <p class="sub">@yield('intro')</p>

                @if(session('notice'))
                    <p class="message" role="status">{{ session('notice') }}</p>
                @endif
                @php
                    // Use the validation errors from this request if the view bag is empty.
                    $formErrors = $errors ?? null;
                    if (!$formErrors?->any()) {
                        $formErrors = session('errors');
                    }
                @endphp
                @if($formErrors?->any())
                    <div class="message error" role="alert">
                        @if(request()->routeIs('register'))<strong>Check your details</strong>@endif
                        @foreach($formErrors->all() as $error)
                            <div>{{ $error }}</div>
                        @endforeach
                    </div>
                @endif

                @yield('fields')
            </div>
        </div>
    </main>
    <script src="{{ asset('dmeas-portal.js') }}" defer></script>
@endif
<footer><div class="wrap foot">
    <span>DMEAS <span class="divider">/</span> Sri Lanka</span>
    <span>Disaster Management and Emergency Alert System</span>
</div></footer>
</body>
</html>
