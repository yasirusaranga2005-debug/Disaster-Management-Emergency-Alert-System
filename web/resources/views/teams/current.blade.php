@php
    $local = fn ($time) => \Carbon\CarbonImmutable::parse($time,'UTC')->setTimezone('Asia/Colombo');
@endphp
<div id="team-jobs" data-viewer="{{ $viewer }}">
    @if($team)
        <div class="dm-panel rp-team">
            <div class="rp-row">
                <div>
                    <small>My team</small>
                    <h3>{{ $team->name }}</h3>
                    <p>{{ $team->authority }} · {{ $team->district }}</p>
                </div>
                <span class="rp-badge {{ $team->state === 'Available' ? 'ready' : '' }}">{{ $team->state }}</span>
            </div>
            <details id="rp-roster">
                <summary>Team members ({{ $team->members->count() }})</summary>
                <ul>
                    @foreach($team->members as $member)
                        <li>{{ $member->name }}{{ (int)$member->id === $viewer ? ' (you)' : '' }}</li>
                    @endforeach
                </ul>
            </details>
        </div>
    @endif
    @forelse($jobs as $job)
        <article class="dm-panel rp-job">
            <div class="rp-row">
                <div>
                    <small>{{ $job->category }} · {{ $job->confirmed_severity }} severity · {{ $job->district }}</small>
                    <h3>{{ $job->title }}</h3>
                    <code>{{ $job->reference }}</code>
                </div>
                <span class="rp-badge ready">{{ $job->progress }}</span>
            </div>
            <a href="{{ route('routing.tracking', ['job'=>$job->id]) }}">Team tracking →</a>
            <dl class="rp-fields">
                <div><dt>Incident status</dt><dd>{{ $job->status }}</dd></div>
                <div><dt>Landmark</dt><dd>{{ $job->landmark ?? 'Not provided' }}</dd></div>
                <div><dt>Assigned at · Sri Lanka</dt><dd>{{ $local($job->assigned_at)->format('d M Y, H:i') }}</dd></div>
            </dl>
            <div class="rp-row rp-location">
                <div><b>Reported location</b><p>{{ $job->latitude }}, {{ $job->longitude }} · Radius {{ number_format($job->radius_m) }} m</p></div>
                <button type="button" class="rp-light" data-map="{{ $job->id }}" id="rp-open-{{ $job->id }}"
                        data-lat="{{ $job->latitude }}" data-lng="{{ $job->longitude }}" data-radius="{{ $job->radius_m }}"
                        data-ref="{{ $job->reference }}">Show map</button>
            </div>
            <small>Opening the map requests tiles for this area from OpenStreetMap.</small>
            <div class="rp-track">
                <b>Team progress</b>
                <ol class="rp-steps">
                    @foreach($steps as $step)
                        @php($event = $job->events->get($loop->index))
                        <li class="{{ $event ? 'recorded' : ($job->next === $step ? 'next' : '') }}">
                            <span aria-hidden="true">{{ $event ? '✓' : $loop->iteration }}</span>
                            <div>{{ $step }}
                                @if($event)
                                    <small>{{ $local($event->recorded_at)->format('d M, H:i') }}</small>
                                @elseif($job->next === $step)
                                    <small>Next step</small>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ol>
                @if($job->next)
                    <form class="rp-row" method="post" data-step="{{ $job->next }}" data-ref="{{ $job->reference }}"
                          action="{{ route('routing.progress',$job->id) }}">
                        @csrf
                        <input type="hidden" name="progress" value="{{ $job->next }}">
                        <small>This updates your team and the assigned officer.</small>
                        <button type="submit" id="rp-next-{{ $job->id }}">{{ match($job->next) {
                            'Acknowledged' => 'Acknowledge assignment', 'En route' => 'Mark en route',
                            'On scene' => 'Mark on scene', default => 'Mark work complete',
                        } }}</button>
                    </form>
                @else
                    <p>Work complete. Your team remains busy until the officer or administrator releases it.</p>
                @endif
            </div>
        </article>
    @empty
        <div class="dm-panel rp-job">
            <h3>No active assignments</h3>
            <p>{{ !$team ? 'You are not on a response team yet. Contact your administrator.' :
                ($team->state === 'Available' ? 'Your team is available. New assignments will appear here automatically.' :
                'Check your team status with the administrator or assigned officer.') }}</p>
        </div>
    @endforelse
</div>