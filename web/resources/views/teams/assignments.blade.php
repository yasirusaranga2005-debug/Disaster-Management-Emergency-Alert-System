@foreach($rows as $r)
    @php
        $activeJobs = $r->history->whereNull('released_at');
        $pastJobs = $r->history->whereNotNull('released_at');
    @endphp
    <div class="ir-office">
        <div class="row">
            <h3>{{ $r->authority }}</h3>
            <span class="hint">Referred {{ $local($r->routed_at) }}</span>
        </div>
        @foreach($activeJobs as $job)
            <div class="row subrow">
                <div>
                    <strong>{{ $job->name }}</strong>
                    <p class="hint muted">Assigned {{ $local($job->assigned_at) }}</p>
                    <a class="ir-jump" href="{{ route('routing.tracking', ['job'=>$job->id]) }}">Team tracking →</a>
                    @if($job->events->isNotEmpty())
                        <details class="rp-history" id="events-{{ $job->id }}">
                            <summary id="ir-events-{{ $job->id }}">Team progress · {{ $job->progress }}</summary>
                            <ol>
                                @foreach($job->events as $ev)
                                    <li>{{ $ev->progress }} · {{ $local($ev->recorded_at) }}</li>
                                @endforeach
                            </ol>
                        </details>
                    @endif
                </div>
                <div class="row">
                    <span class="chip ok">{{ $job->progress }}</span>
                    <form method="POST" action="{{ route('routing.release',$job->id) }}"
                          data-team="{{ $job->name }}" data-ref="{{ $r->reference }}"
                          onsubmit="return confirm('Release ' + this.dataset.team + ' from ' + this.dataset.ref + '? The incident stays open.')">
                        @csrf
                        <button type="submit" id="release-{{ $job->id }}" class="rp-light">Release team</button>
                    </form>
                </div>
            </div>
        @endforeach
        @if(!$r->eligible && $r->current && $r->situation !== 'Situation Under Control')
            <p class="explain">New assignments are unavailable. Check the routing rules and officer links.</p>
        @elseif($r->eligible)
            @forelse($r->available as $team)
                <div class="row subrow">
                    <div>
                        <strong>{{ $team->name }}</strong>
                        <p class="hint muted">Available · {{ $team->members->count() }} {{ $team->members->count() === 1 ? 'responder' : 'responders' }}</p>
                    </div>
                    <form method="POST" action="{{ route('routing.assign',$r->id) }}" data-team="{{ $team->name }}" data-ref="{{ $r->reference }}"
                          onsubmit="return confirm('Assign ' + this.dataset.team + ' to ' + this.dataset.ref + ' in DMEAS?')">
                        @csrf
                        <input type="hidden" name="team_id" value="{{ $team->id }}">
                        <input type="hidden" name="version" value="{{ $team->version }}">
                        <input type="hidden" name="authority_version" value="{{ $r->authority_version }}">
                        <button type="submit" id="assign-{{ $r->id }}-{{ $team->id }}">Assign team</button>
                    </form>
                </div>
            @empty
                @if($r->history->whereNull('released_at')->isEmpty())
                    <p class="explain">No available team at this authority. Check team status and roster with an administrator.</p>
                @endif
            @endforelse
        @endif
        @if($pastJobs->isNotEmpty())
            <details class="ir-past" id="ir-past-{{ $r->id }}">
                <summary id="ir-past-toggle-{{ $r->id }}">Released teams · {{ $pastJobs->count() }} {{ $pastJobs->count() === 1 ? 'assignment' : 'assignments' }}</summary>
                @foreach($pastJobs as $past)
                    <div class="ir-release">
                        <strong>{{ $past->name }}</strong>
                        <span class="hint">Assigned {{ $local($past->assigned_at) }}</span>
                        <span class="hint">Released {{ $local($past->released_at) }}</span>
                    </div>
                    @if($past->events->isNotEmpty())
                        <details class="rp-history" id="events-{{ $past->id }}">
                            <summary id="ir-events-{{ $past->id }}">Team progress · {{ $past->progress }}</summary>
                            <ol>
                                @foreach($past->events as $ev)
                                    <li>{{ $ev->progress }} · {{ $local($ev->recorded_at) }}</li>
                                @endforeach
                            </ol>
                        </details>
                    @endif
                @endforeach
            </details>
        @endif
    </div>
@endforeach

{{-- One set of status controls for the whole incident, even with several authorities. --}}
@php
    $r = $rows->firstWhere('current', true) ?? $rows->first();
@endphp
<div class="rp-situation">
    <div class="row">
        <strong>Incident status · {{ $r->situation }}</strong>
        <details id="trail-{{ $r->id }}" class="rp-history">
            <summary id="ir-trail-{{ $r->id }}">Status history</summary>
            <ol>
                @foreach($r->timeline as $stage)
                    <li>{{ $stage->status }} · {{ $local($stage->recorded_at) }}</li>
                @endforeach
            </ol>
        </details>
    </div>
    @if($r->choices)
        <p class="hint muted">Updates apply to this entire incident and appear in My reports.</p>
        <div class="rp-controls">
            @foreach($r->choices as $choice)
                <form method="POST" action="{{ route('routing.situation',$r->verification_id) }}"
                      data-situation="{{ $choice }}" data-reference="{{ $r->reference }}">
                    @csrf
                    <input type="hidden" name="status" value="{{ $choice }}">
                    <input type="hidden" name="sequence" value="{{ $r->timeline->last()->sequence_no }}">
                    <input type="hidden" name="version" value="{{ $r->responseVersion }}">
                    <button type="submit" id="set-{{ $r->id }}-{{ $loop->index }}" class="rp-light">
                        {{ $choice === 'Closed' ? 'Close incident' : $choice }}
                    </button>
                </form>
            @endforeach
        </div>
    @elseif($r->situation === 'Closed')
        <p class="hint muted">Closed · History retained</p>
    @elseif($r->current && $r->live)
        <p class="hint muted">Release all active teams across all authorities before closing this incident.</p>
    @else
        <p class="hint muted">This referral is read-only. Check the latest verification.</p>
    @endif
</div>