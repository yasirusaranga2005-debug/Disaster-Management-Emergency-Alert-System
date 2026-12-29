@extends('auth.layout')

@section('title', 'Dashboard')

@section('content')

    <div class="dm-intro">
        <div>
        <h1>

        {{ $user->role->name }} Dashboard

    </h1>

        <p style="overflow-wrap: anywhere;">

        Welcome, {{ $user->name }}.

    </p>
        </div>
        @if ($user->hasVerifiedEmail())

    <p class="dm-verified">Email verified</p>

@else
        <div class="dm-verify">

    <p>
        {{ session('notice', 'Your email is not verified yet.') }}
    </p>

    <form method="POST"
          action="{{ route('verification.send') }}">

        @csrf

        <button type="submit">
            Send verification email
        </button>

    </form>
        </div>
        @endif
    </div>
@can('reviewAny', \App\Models\Incident::class)
    <a class="dm-panel dm-reports"
       href="{{ route('officer.reviews.index') }}">

        <span>
            <b>Review reports</b>
            <small>
                Check pending incidents, locations and evidence.
            </small>
        </span>

        <svg width="22" height="22"
             viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="1.8"
             aria-hidden="true">

            <path d="M4 12h15m-6-6 6 6-6 6"/>
        </svg>
    </a>
@endcan

@if ($user->active && in_array(
    $user->role?->code,
    ['civilian', 'officer'],
    true
))
    <div class="dm-panel dm-feature">
            <h2>Report an incident</h2>
        <p>Describe what happened and mark the location. A government officer will review your report.</p>

        <a href="{{ route('reports.create') }}">
                <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 4v16M4 12h16"/></svg>
                Report a disaster
            </a>
        </div>
        <a class="dm-panel dm-reports" href="{{ route('my-reports.index') }}">
            <svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" aria-hidden="true"><path d="M5 3h14v18H5z M8 8h8M8 12h8M8 16h5"/></svg>
            <span><b>My reports</b><small>Follow status updates and view evidence for each report.</small></span>
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 12h15m-6-6 6 6-6 6"/></svg>
        </a>
@endif
    @if($user->active && $user->hasVerifiedEmail())
        @if($user->role->code === 'responder')
            @include('teams.inbox')
        @elseif($user->role->code === 'officer')
            <a class="dm-panel dm-reports" href="{{ route('routing.assignments') }}">
                <span>
                    <b>Team assignments</b>
                    <small>Assign available teams to your referrals and check their history.</small>
                </span>
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true">
                    <path d="M4 12h15m-6-6 6 6-6 6"/>
                </svg>
            </a>
        @endif
    @endif
@endsection