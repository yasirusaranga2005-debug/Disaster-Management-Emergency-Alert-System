@extends('routing.panel')
@section('title', 'Response teams')
@section('intro', 'Group responders by authority. A responder can be on one roster at a time.')
@section('workspace')
<div class="split">
    <div id="ar-list">
        @fragment('list')
        <div id="ar-content" class="panel">
            @php
                $allRows = $teams;
                $includingInactive = request()->boolean('include_inactive');
                $normalRows = $allRows->reject(static fn ($entry) => !$entry->active && !$entry->job
                    && \App\Services\ExampleReview::flagged($entry->name));
                $omitted = $allRows->count() - $normalRows->count();
                $teams = $includingInactive ? $allRows : $normalRows;
            @endphp
            <div class="row pad">
                <h2>Teams ({{ $teams->count() }})</h2>
                <a href="{{ route('routing.authorities') }}">Authorities</a>
            </div>
            @if($omitted)
                <div class="pad">
                    <a href="{{ route('routing.teams', $includingInactive ? [] : ['include_inactive'=>1]) }}">
                        {{ $includingInactive ? 'Return to directory' : 'Show archived entries ('.$omitted.')' }}
                    </a>
                </div>
            @endif
            @forelse($teams as $team)
                <article class="card">
                    <div class="row">
                        <h3>{{ $team->name }}</h3>
                        <span class="chip {{ $team->state === 'Available' ? 'ok' : ($team->job ? '' : 'hold') }}">{{ $team->state }}</span>
                    </div>
                    <p class="hint muted">{{ $team->authority }} · {{ $team->district }}</p>
                    <p class="muted">{{ $team->members->pluck('name')->implode(', ') ?: 'No members' }}</p>
                    <div class="row subrow">
                        <span class="hint">{{ $team->members->count() }} {{ $team->members->count() === 1 ? 'member' : 'members' }}</span>
                        @if($team->job)
                            <form method="POST" action="{{ route('routing.release',$team->job) }}"
                                  onsubmit="return confirm('Release this team from its current assignment? This removes it from responder dashboards.')">
                                @csrf
                                <button class="team-release" type="submit">Release team</button>
                            </form>
                        @else
                            <a class="action" id="team-{{ $team->id }}" href="{{ route('routing.teams',['edit'=>$team->id]) }}#ar-editor">Manage</a>
                        @endif
                    </div>
                </article>
            @empty
                @if($omitted)<p class="card">No other teams to display.</p>@else
                <p class="card">No teams yet. Select an authority and at least one responder to create your first available team.</p>
                @endif
            @endforelse
        </div>
        @endfragment
    </div>
    <div id="ar-editor" class="editor panel pad" style="scroll-margin-top:100px">
        <div class="row">
            <h2>{{ $edit ? 'Manage team' : 'Create team' }}</h2>
            @if($edit)<a href="{{ route('routing.teams') }}">New team</a>@endif
        </div>
        @if($edit && $edit->job)
            <p class="explain">The team is busy. Release it before changing the roster.</p>
        @elseif(!$edit && $authorities->isEmpty())
            <p class="explain"><a href="{{ route('routing.authorities') }}">Add an active authority</a> to get started.</p>
        @else
            <form method="POST" action="{{ route('routing.teams.save') }}">
                @csrf
                @if($edit)
                    <input type="hidden" name="team_id" value="{{ $edit->id }}">
                    <input type="hidden" name="version" value="{{ (int) old('version',$edit->version) }}">
                    <p class="muted"><strong>{{ $edit->name }}</strong></p>
                    <p class="hint">{{ $edit->authority }} · {{ $edit->district }}</p>
                    <p class="hint muted">The team name and authority stay fixed for past assignments.</p>
                @else
                    <label for="team-name">Team name</label>
                    <input id="team-name" name="name" maxlength="120" required value="{{ is_string(old('name')) ? old('name') : '' }}">
                    <label for="team-agency">Authority</label>
                    <select id="team-agency" name="authority_id" required>
                        <option value="">Select an authority</option>
                        @foreach($authorities as $a)
                            <option value="{{ $a->id }}" @selected(old('authority_id') == $a->id)>{{ $a->name }} · {{ $a->district }}</option>
                        @endforeach
                    </select>
                @endif
                <label for="team-active">Team status</label>
                <select id="team-active" name="active">
                    <option value="1" @selected(old('active',$edit?->active ?? 1) == 1)>Active</option>
                    <option value="0" @selected(old('active',$edit?->active ?? 1) == 0)>Inactive</option>
                </select>
                @php
                    $selected = (array) old('members', $errors->any() ? [] : ($edit?->members->pluck('id')->all() ?? []));
                @endphp
                <fieldset>
                    <legend>Emergency responders</legend>
                    <div class="checks">
                        @forelse($responders as $member)
                            <label>
                                <input type="checkbox" name="members[]" value="{{ $member->id }}" @checked(in_array($member->id,$selected))>
                                {{ $member->name }} · #{{ $member->id }}
                            </label>
                        @empty
                            <p class="hint">No free verified responders. Check <a href="{{ route('dashboard',['role'=>'admin','panel'=>'staff']) }}">Staff accounts</a> or another team’s roster.</p>
                        @endforelse
                    </div>
                </fieldset>
                @if($edit && $edit->members->pluck('id')->diff($responders->pluck('id'))->isNotEmpty())
                    <p class="explain">Some members are no longer eligible. Saving removes them from this roster.</p>
                @endif
                <p class="hint muted">To move a member, untick their name and save. If the roster is empty, set the team to Inactive first.</p>
                <div class="row bottom">
                    <button type="submit">{{ $edit ? 'Save changes' : 'Create team' }}</button>
                    @if($edit)<a href="{{ route('routing.teams') }}">Cancel</a>@endif
                </div>
            </form>
        @endif
    </div>
</div>
@endsection