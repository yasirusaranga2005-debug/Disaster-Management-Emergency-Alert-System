@extends('auth.layout')
@section('title', 'My profile')
@section('content')
@php
    $role=$user->role->code;
    $verified=$user->hasVerifiedEmail();
    $initials=collect(preg_split('/\s+/u',trim($user->name),-1,PREG_SPLIT_NO_EMPTY))
        ->take(2)->map(fn($part)=>mb_strtoupper(mb_substr($part,0,1)))->join('');
    $zone='Asia/Colombo';
    $icons=[
        'person'=>'M16 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0M4 21v-2a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v2',
        'lock'=>'M5 10h14v11H5z M8 10V7a4 4 0 0 1 8 0v3 M12 14v3',
        'camera'=>'M3 7h4l2-3h6l2 3h4v13H3z M16 13a4 4 0 1 1-8 0 4 4 0 0 1 8 0',
        'tick'=>'M4 12l5 5L20 6',
        'calendar'=>'M3 5h18v16H3z M7 3v4m10-4v4M3 10h18M8 15h1m5 0h1',
        'clock'=>'M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0M12 6v6l4 2',
        'pin'=>'M20 10q0 5-8 12Q4 15 4 10a8 8 0 1 1 16 0M15 10a3 3 0 1 1-6 0 3 3 0 0 1 6 0',
        'bell'=>'M4 17h16q-2-2-2-8a6 6 0 0 0-12 0q0 6-2 8M10 20q2 3 4 0',
        'right'=>'M9 5l7 7-7 7',
        'shield'=>'M12 2 3 6v5q0 8 9 11 9-3 9-11V6z M8 12l3 3 5-6',
        'mail'=>'M3 5h18v14H3z M3 6l9 7 9-7',
        'device'=>'M3 4h18v13H3z M8 21h8m-4-4v4',
        'building'=>'M2 9l10-6 10 6Z M5 12v6m5-6v6m4-6v6m5-6v6M2 21h20',
    ];
    $ico=static fn($key)=>new \Illuminate\Support\HtmlString('<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" aria-hidden="true"><path d="'.$icons[$key].'"/></svg>');
@endphp
<link rel="stylesheet" href="{{ asset('dmeas-profile.css') }}">
<div id="my-account" class="mp">
    <div class="mp-top">
        <div><h1>My profile</h1><p>Manage your personal details and account security.</p></div>
        <nav aria-label="Account pages">
            <a href="{{ route('routing.profile') }}" @if(!$security) aria-current="page" @endif>{{ $ico('person') }} Profile</a>
            <a href="{{ route('routing.profile.security') }}" @if($security) aria-current="page" @endif>{{ $ico('shield') }} Security</a>
        </nav>
    </div>
    @if(session('profile_notice') || session('notice'))
        <div class="mp-notice" role="status">{{ session('profile_notice') ?? session('notice') }}</div>
    @endif
    @if($errors->any())
        <div role="alert" tabindex="-1" id="mp-feedback">
            @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
        </div>
    @endif
    @unless($verified)
        <div class="mp-warning">Verify your email to access your role settings and change your email.
            <form method="POST" action="{{ route('verification.send') }}">@csrf
                <button type="submit" class="mp-light">Send verification email</button>
            </form>
        </div>
    @endunless
    @if(!$security)
    <div class="mp-grid">
        <aside class="mp-card mp-id">
            <div class="mp-art" aria-hidden="true">
                <svg viewBox="0 0 400 126" width="400" height="126" preserveAspectRatio="xMidYMid slice">
                    <rect width="400" height="126" fill="#d9eaf2"/>
                    <path fill="#c2dfd9" d="M0 0h92L61 43 0 76zM286 0h114v54l-50 17-34-17zM102 126l53-51 38 51z"/>
                    <path fill="#a9d4e8" d="M0 87C45 95 63 62 108 68S178 125 221 102 250 61 278 73 321 123 400 92v40H0"/>
                    <g stroke="#fff" stroke-width="4" opacity=".92" fill="none">
                        <path d="M-4 22l134 52 86-36 76 10L332-5M122-3 85 44l-37 94M148-3l38 53 46 77M219-3l-3 41 32 20 94-8 61 26M387-4l-46 53-38 82M-2 58l72 24"/>
                        <path d="M-9 116 62 74l34-14 50-64M87 135l53-69 121-47 150 19" stroke-width="2"/>
                    </g>
                    <path d="M7 100Q54 88 72 52T145 38L226 61 316 31" stroke="#407ea0" stroke-width="2" fill="none" stroke-dasharray="5 5"/>
                    <circle cx="72" cy="51" r="5" fill="#2c6890" stroke="white" stroke-width="2"/>
                    <circle cx="316" cy="31" r="22" fill="#136484" opacity=".12"/>
                    <circle cx="316" cy="31" r="12" fill="#236388" stroke="white" stroke-width="3"/>
                    <circle cx="316" cy="31" r="4" fill="#ffd083"/>
                </svg>
            </div>
            <div class="mp-idbody">
                <div class="mp-avatar" aria-hidden="true">
                    @if($hasPhoto)<img src="{{ route('routing.profile.photo') }}" alt="">@else{{ $initials }}@endif
                </div>
                <h2>{{ $user->name }}</h2>
                <p>{{ $user->role->name }}</p>
                <details class="mp-upload" @if($errors->has('photo')) open @endif>
                    <summary>{{ $ico('camera') }} {{ $hasPhoto?'Change photo':'Add photo' }}</summary>
                    @if(\App\Services\ProfilePhoto::supported())
                    <form action="{{ route('routing.profile.upload') }}" method="POST" enctype="multipart/form-data">
                        @csrf
                        <input type="hidden" name="version" value="{{ $version }}">
                        <label for="mp-photo">Choose a JPG or PNG</label>
                        <input type="file" name="photo" id="mp-photo" accept="image/jpeg,image/png" required>
                        <small>Up to 2 MB. Cropped to a square and visible only to you.</small>
                        <img hidden id="mp-preview" alt="Selected photo preview" width="88" height="88">
                        <button type="submit">Save photo</button>
                    </form>
                    @else
                        <p>Photo uploads require the PHP GD extension. Contact your administrator.</p>
                    @endif
                    @if($hasPhoto)
                    <form method="POST" action="{{ route('routing.profile.remove') }}" data-confirm="Remove your profile photo and display your initials?">
                        @csrf
                        <input type="hidden" name="version" value="{{ $version }}">
                        <button class="mp-danger">Remove photo</button>
                    </form>
                    @endif
                </details>
                <dl>
                    <div><dt>{{ $ico('calendar') }} Member since</dt><dd>{{ $user->created_at?->timezone($zone)->format('d M Y') ?? 'Unavailable' }}</dd></div>
                    <div><dt>{{ $ico('clock') }} Last sign-in</dt><dd>{{ $local($login) }}</dd></div>
                </dl>
                <small>Times shown in Sri Lanka time</small>
            </div>
        </aside>
        <div class="mp-stack">
            <div class="mp-card">
                <h2 class="mp-head">{{ $ico('person') }} Personal details</h2>
                <form method="POST" action="{{ route('routing.profile.details') }}" class="mp-body">
                    @csrf
                    <input type="hidden" name="version" value="{{ $version }}">
                    <div class="mp-fields">
                        <div><label for="mp-name">Full name</label>
                            <input id="mp-name" name="name" autocomplete="name" maxlength="120" required
                                value="{{ is_string(old('name')) ? old('name') : $user->name }}"></div>
                        <div><label for="mp-phone">Phone number <small>(optional)</small></label>
                            <input type="tel" id="mp-phone" name="phone" maxlength="25" autocomplete="tel" placeholder="+94 77 123 4567"
                                value="{{ session()->hasOldInput('phone') ? (is_string(old('phone')) ? old('phone') : '') : $user->phone }}"></div>
                    </div>
                    <div class="mp-email">
                        <div><b>Email address</b>
                            <div>{{ $user->email }}</div>
                        </div>
                        @if($verified)<span class="mp-pill">{{ $ico('tick') }} Verified</span>@endif
                        @if($verified)<a href="{{ route('routing.profile.security') }}#mp-email">Change email</a>@endif
                    </div>
                    <div class="mp-actions"><button type="submit">Save changes</button></div>
                </form>
            </div>
            @if($verified)
            <div class="mp-card">
            @if($role==='civilian')
                <h2 class="mp-head">{{ $ico('bell') }} Alert settings</h2>
                <a class="mp-line" href="{{ route('alerts.index') }}"><span class="mp-symbol">{{ $ico('pin') }}</span>
                    <span><b>Alert location</b><small data-expires="{{ $until ? \Carbon\CarbonImmutable::parse($until,'UTC')->timestamp : 0 }}">{{ $until?'Active until '.$local($until):'No active location' }}</small></span>{{ $ico('right') }}</a>
                <a class="mp-line" href="{{ route('alerts.index') }}#bp"><span class="mp-symbol">{{ $ico('bell') }}</span>
                    <span><b>Browser notifications</b><small>{{ $registered?'Registered on this browser':'No active registration on this browser' }}</small></span>{{ $ico('right') }}</a>
            @elseif($role==='officer')
                <h2 class="mp-head">{{ $ico('building') }} Linked authorities</h2>
                @forelse($offices as $office)
                    <div class="mp-line"><span class="mp-symbol">{{ $ico('building') }}</span><span><b>{{ $office->name }}</b><small>{{ $office->district }}</small></span></div>
                @empty
                    <p class="mp-body">No active authority links. Contact your administrator to check your district and office.</p>
                @endforelse
            @elseif($role==='responder')
                <h2 class="mp-head">{{ $ico('shield') }} My response team</h2>
                @if($team)
                    <a class="mp-line" href="{{ route('dashboard',['role'=>'responder']) }}"><span class="mp-symbol">{{ $ico('building') }}</span>
                        <span><b>{{ $team->name }}</b><small>{{ $team->office }} · {{ $team->district }} · {{ $team->state }}</small></span>{{ $ico('right') }}</a>
                @else
                    <p class="mp-body">No active team membership. Contact your administrator to check your team.</p>
                @endif
            @else
                <h2 class="mp-head">{{ $ico('shield') }} Administrator access</h2>
                <a class="mp-line" href="{{ route('dashboard',['role'=>'admin','panel'=>'staff']) }}"><span class="mp-symbol">{{ $ico('person') }}</span><span><b>Staff accounts</b><small>Manage staff access and invitations</small></span>{{ $ico('right') }}</a>
                <a class="mp-line" href="{{ route('routing.monitor') }}"><span class="mp-symbol">{{ $ico('clock') }}</span><span><b>System monitoring</b><small>Review account activity and service health</small></span>{{ $ico('right') }}</a>
            @endif
            </div>
            @endif
        </div>
    </div>
    @else
        @include('profile-security')
    @endif
</div>
<script src="{{ asset('dmeas-profile.js') }}" defer></script>
@endsection
