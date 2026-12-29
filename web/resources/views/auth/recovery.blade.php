@extends('auth.portal')
@section('title', isset($token) ? 'Choose a new password' : 'Forgot password?')
@section('intro', isset($token)
    ? 'Confirm your email and enter your new password twice.'
    : 'Enter your account email address to request a password reset link.')
@section('caption', 'Account access')
@section('context', 'Use the email address you registered with or the one that received your staff invitation.')
@section('fields')
    @php
        $email = old('email', request()->query('email', ''));
    @endphp
    <form method="POST" action="{{ route(isset($token) ? 'password.update' : 'password.email') }}">
        @csrf
        <label for="email">Email address</label>
        <div class="field">
            <svg class="icon" aria-hidden="true"><use href="#i-mail"/></svg>
            <input id="email" type="email" name="email" autocomplete="username" maxlength="254"
                   value="{{ is_string($email) ? $email : '' }}" required>
        </div>
        @isset($token)
            <input type="hidden" name="token" value="{{ $token }}">
            <label for="new">New password</label>
            <div class="field">
                <svg class="icon" aria-hidden="true"><use href="#i-lock"/></svg>
                <input id="new" type="password" name="password" aria-describedby="length"
                       autocomplete="new-password" minlength="15" required>
            </div>
            <p id="length" class="hint">Use at least 15 characters.</p>
            <label for="confirm">Confirm password</label>
            <div class="field">
                <svg class="icon" aria-hidden="true"><use href="#i-lock"/></svg>
                <input id="confirm" type="password" name="password_confirmation"
                       autocomplete="new-password" minlength="15" required>
            </div>
        @endisset
        <button type="submit" class="btn">
            {{ isset($token) ? 'Change password' : 'Email reset link' }}
            <svg class="icon" aria-hidden="true"><use href="#i-next"/></svg>
        </button>
    </form>
    <p class="alternate"><a href="{{ route('login') }}">
        <svg class="icon back" aria-hidden="true"><use href="#i-next"/></svg>Back to sign in
    </a></p>
@endsection
