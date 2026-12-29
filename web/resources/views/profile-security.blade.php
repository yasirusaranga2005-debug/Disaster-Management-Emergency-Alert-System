@php
    $stamp=static fn($time)=>\Carbon\CarbonImmutable::createFromTimestamp($time)->setTimezone('Asia/Colombo')->format('d M Y, H:i');
@endphp
@if($role==='civilian' && config('browser_push.enabled'))
    <div class="mp-hint">{{ $ico('bell') }} <div>Changing your password or email, or signing out other sessions, clears browser notification registrations. Enable them again in <a href="{{ route('alerts.index') }}#bp">Local alerts</a>.</div></div>
@endif
<div class="mp-grid mp-security">
    <div class="mp-stack">
        <div class="mp-card">
            <h2 class="mp-head">{{ $ico('lock') }} Change password</h2>
            <form method="POST" action="{{ route('routing.profile.password') }}" class="mp-body">
                @csrf
                <input type="hidden" name="version" value="{{ $version }}">
                <label for="mp-current">Current password</label>
                <input type="password" id="mp-current" name="current_password" required autocomplete="current-password">
                <label for="mp-new">New password</label>
                <input type="password" id="mp-new" name="password" required minlength="15" autocomplete="new-password" aria-describedby="mp-pass-rule">
                <small id="mp-pass-rule">Use at least 15 characters, up to 72 bytes. A phrase with several words works well.</small>
                <label for="mp-repeat">Confirm new password</label>
                <input type="password" id="mp-repeat" name="password_confirmation" required autocomplete="new-password">
                <div class="mp-actions"><small>Other sessions will be signed out.</small><button>Change password</button></div>
            </form>
        </div>
        <div class="mp-card" id="mp-email">
            <h2 class="mp-head">{{ $ico('mail') }} Sign-in email</h2>
            <div class="mp-body">
                <strong>{{ $user->email }}</strong>
                @if($verified)
                    @if($pending)
                        <p>Enter both codes in this browser by {{ $stamp($pending['expires']) }} (Sri Lanka time). You have {{ 5-$pending['tries'] }} attempts left.</p>
                        <form method="POST" action="{{ route('routing.profile.confirm') }}">
                            @csrf
                            <input type="hidden" name="version" value="{{ $version }}">
                            <label for="mp-old-code">Current email code</label>
                            <input type="text" id="mp-old-code" name="old_code" inputmode="numeric" maxlength="8" pattern="[0-9]{8}" required autocomplete="off">
                            <label for="mp-new-code">New email code <small>({{ $pending['email'] }})</small></label>
                            <input type="text" id="mp-new-code" name="new_code" inputmode="numeric" maxlength="8" pattern="[0-9]{8}" required autocomplete="off">
                            <label for="mp-code-pw">Current password</label>
                            <input type="password" id="mp-code-pw" name="current_password" autocomplete="current-password" required>
                            <div class="mp-actions"><small>Other sessions will be signed out.</small><button>Confirm email change</button></div>
                        </form>
                        <form class="mp-cancel" method="POST" action="{{ route('routing.profile.cancel') }}">
                            @csrf
                            <input type="hidden" name="version" value="{{ $version }}">
                            <button class="mp-danger">Cancel email change</button>
                        </form>
                    @else
                        <details @if($errors->has('email') || session('profile_form')==='routing.profile.email') open @endif>
                            <summary>Change email</summary>
                            <p>We will send a different eight-digit code to each address. Your current sign-in email stays the same until you confirm both codes within 15 minutes.</p>
                            <form method="POST" action="{{ route('routing.profile.email') }}">
                                @csrf
                                <input type="hidden" name="version" value="{{ $version }}">
                                <label for="mp-new-email">New email address</label>
                                <input type="email" id="mp-new-email" name="email" autocomplete="email" maxlength="254" required>
                                <label for="mp-email-pw">Current password</label>
                                <input type="password" id="mp-email-pw" name="current_password" autocomplete="current-password" required>
                                <div class="mp-actions"><button>Send verification codes</button></div>
                            </form>
                        </details>
                    @endif
                @else
                    <p>Verify this email before requesting a change.</p>
                @endif
            </div>
        </div>
    </div>
    <div class="mp-stack">
        <div class="mp-card">
            <h2 class="mp-head">{{ $ico('device') }} Recent sessions</h2>
            @forelse($sessions ?? [] as $session)
                <div class="mp-line">
                    <span class="mp-symbol">{{ $ico('device') }}</span>
                    <span><b>{{ $session['device'] }}</b><small>{{ $stamp($session['at']) }}</small></span>
                    @if($session['current'])<span class="mp-pill">This session</span>@endif
                </div>
            @empty
                <p class="mp-body">Session history is unavailable. You can still sign out other sessions.</p>
            @endforelse
            <div class="mp-body mp-under">
                <small>Up to 12 recently seen sessions since tracking began. Closed browsers may still appear.</small>
                <details @if(session('profile_form')==='routing.profile.devices') open @endif>
                    <summary>Sign out other sessions</summary>
                    <form method="POST" action="{{ route('routing.profile.devices') }}" data-confirm="Sign out other sessions? You will stay signed in here.">
                        @csrf
                        <input type="hidden" name="version" value="{{ $version }}">
                        <label for="mp-devices-pw">Current password</label>
                        <input type="password" id="mp-devices-pw" name="current_password" autocomplete="current-password" required>
                        <div class="mp-actions"><button class="mp-light">Sign out other sessions</button></div>
                    </form>
                </details>
            </div>
        </div>
        <div class="mp-card">
            <h2 class="mp-head">{{ $ico('clock') }} Account activity</h2>
            <div class="mp-body">
                <dl>
                    @forelse($activity as $entry)
                        <div><dt>{{ \App\Services\MonitoringLog::ACCOUNT[$entry->action] }}</dt><dd>{{ $local($entry->recorded_at) }}</dd></div>
                    @empty
                        <div><dt>No recent activity recorded.</dt><dd></dd></div>
                    @endforelse
                </dl>
                <small>Times shown in Sri Lanka time</small>
            </div>
        </div>
    </div>
</div>
