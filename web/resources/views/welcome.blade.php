@extends('auth.portal')
@section('title', 'Disaster Management and Emergency Alert System')
@section('landing')
    <section class="hero">
        <div class="wrap">
            <div class="lead">
                <p class="place"><svg class="icon" aria-hidden="true"><use href="#i-pin"/></svg>Sri Lanka</p>
                <h1>Report a disaster.<br><span>Track the response.</span></h1>
                <p class="summary">Share what happened and where. Check your report for updates from the officer handling it.</p>
                <div class="actions">
                    @auth
                        <a class="btn" href="{{ route('dashboard') }}">Go to dashboard
                            <svg class="icon" aria-hidden="true"><use href="#i-next"/></svg>
                        </a>
                    @else
                        <a class="btn" href="{{ route('register') }}">Create a civilian account
                            <svg class="icon" aria-hidden="true"><use href="#i-next"/></svg>
                        </a>
                        <a class="btn outline" href="{{ route('login') }}">Sign in</a>
                    @endauth
                </div>
            </div>
        </div>
    </section>

    <section id="how" class="wrap explain">
        <h2>How reporting works</h2>
        <ol class="steps">
            <li>
                <svg class="art" viewBox="0 0 32 32" aria-hidden="true">
                    <path d="M21 21v5a3 3 0 0 1-3 3H7a3 3 0 0 1-3-3V7a3 3 0 0 1 3-3h9M9 11h6m-6 6h3m-3 6h5"/>
                    <path d="m15 20 1-5L26 5a2.8 2.8 0 0 1 4 4L20 19Z" fill="#ffe1ab"/>
                </svg>
                <div><h3>Submit a report</h3>
                    <p>Sign in, mark the location and describe the incident. Add photos or video if you have them.</p>
                </div>
            </li>
            <li>
                <svg class="art" viewBox="0 0 32 32" aria-hidden="true">
                    <path d="M16 2 5 7v8c0 7 5 11 11 15 6-4 11-8 11-15V7Z"/>
                    <path stroke-width="2.6" stroke="#08766e" d="m10.5 15 4 4 7-8"/>
                </svg>
                <div><h3>Officer review</h3>
                    <p>A government officer checks your report and can refer a verified incident to a local authority.</p>
                </div>
            </li>
            <li>
                <svg class="art" viewBox="0 0 32 32" aria-hidden="true">
                    <path d="M4 7a3 3 0 0 1 3-3h18a3 3 0 0 1 3 3v14a3 3 0 0 1-3 3H14l-8 5v-5a3 3 0 0 1-2-3Z"/>
                    <path stroke="#08766e" d="M9 11h14M9 17h8"/><circle cx="23" cy="17" r="2" fill="#e9992b" stroke="none"/>
                </svg>
                <div><h3>Follow updates</h3>
                    <p>Open <b>My reports</b> to see the current status and when it changed. Updates appear automatically.</p>
                </div>
            </li>
        </ol>
    </section>
    <section id="help" class="help">
        <div class="wrap faq">
            <div>
                <h2>Common questions</h2>
                <p>About accounts and reports</p>
            </div>
            <div>
                <details>
                    <summary>Which account should I use?</summary>
                    <p>Residents can <a href="{{ route('register') }}">create a civilian account</a>.
                       Staff accounts are set up by an administrator. If you received a staff invitation, use the link in that email to set your password.</p>
                </details>
                <details>
                    <summary>Does a report automatically send a response team?</summary>
                    <p>No. Submitting a report records it for review. A government officer decides whether to verify the incident and assign a team. This portal does not provide immediate emergency assistance.</p>
                </details>
                <details>
                    <summary>Where can I find a previous report?</summary>
                    <p>Sign in with the same account you used to report the incident. Open <b>My reports</b> and use the reference from your submission to identify it.</p>
                </details>
                @guest
                    <details>
                        <summary>What if I forget my password?</summary>
                        <p><a href="{{ route('password.request') }}">Request a password reset link</a> using your account email address. Check your inbox and spam folder.</p>
                    </details>
                @endguest
            </div>
        </div>
    </section>
@endsection