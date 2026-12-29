@extends('auth.portal')
@section('title', 'Sign in')
@section('intro', 'Use your civilian or staff account to continue.')
@section('caption', 'Your report history')
@section('context', 'See the latest status and review earlier updates in My reports.')
@section('fields')
    <form method="POST" action="{{ route('login.store') }}">
        @csrf
        <label for="email">Email address</label>
        <div class="field">
            <svg class="icon" aria-hidden="true"><use href="#i-mail"/></svg>
            <input id="email" name="email" type="email" maxlength="254" autocomplete="username"
                   value="{{ is_string(old('email')) ? old('email') : '' }}" required>
        </div>
        <div class="pair">
            <label for="password">Password</label>
            <a href="{{ route('password.request') }}">Forgot password?</a>
        </div>
        <div class="field">
            <svg class="icon" aria-hidden="true"><use href="#i-lock"/></svg>
            <input id="password" name="password" type="password" autocomplete="current-password" required>
        </div>
        <button type="submit" class="btn">Sign in <svg class="icon" aria-hidden="true"><use href="#i-next"/></svg></button>
    </form>
    <p class="alternate">New to DMEAS? <a href="{{ route('register') }}">Create a civilian account</a></p>
@endsection
