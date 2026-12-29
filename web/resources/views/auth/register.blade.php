@extends('auth.portal')
@section('caption', 'What to include')
@section('context', 'The location, time and photos you provide help an officer review your report.')
@if(session('civilian_registered'))
    @section('title', 'Account created')
    @section('intro', 'Check your inbox for a verification link. If you cannot find it, check your spam folder.')
    @section('fields')
        <a class="btn" href="{{ route('login') }}">Sign in <svg class="icon" aria-hidden="true"><use href="#i-next"/></svg></a>
    @endsection
@else
    @section('title', 'Create your account')
    @section('variant', 'signup')
    @section('intro', 'Register as a civilian to report and track incidents.')
    @section('fields')
        <form method="POST" action="{{ route('register.store') }}">
            @csrf
            <label for="name">Full name</label>
            <div class="field">
                <svg class="icon" aria-hidden="true"><use href="#i-person"/></svg>
                <input id="name" name="name" type="text" autocomplete="name" maxlength="120"
                       value="{{ is_string(old('name')) ? old('name') : '' }}" required>
            </div>
            <label for="email">Email address</label>
            <div class="field">
                <svg class="icon" aria-hidden="true"><use href="#i-mail"/></svg>
                <input id="email" type="email" name="email" autocomplete="email" maxlength="254"
                       value="{{ is_string(old('email')) ? old('email') : '' }}" required>
            </div>
            <label for="phone">Phone number <span>(optional)</span></label>
            <div class="field">
                <svg class="icon" aria-hidden="true"><use href="#i-phone"/></svg>
                <input id="phone" type="tel" name="phone" autocomplete="tel" maxlength="25"
                       placeholder="+94 77 123 4567" value="{{ is_string(old('phone')) ? old('phone') : '' }}">
            </div>
            <div class="passwords">
                <div>
                    <label for="password">Password</label>
                    <div class="field">
                        <svg class="icon" aria-hidden="true"><use href="#i-lock"/></svg>
                        <input id="password" type="password" name="password" aria-describedby="length"
                               autocomplete="new-password" minlength="8" required>
                    </div>
                </div>
                <div>
                    <label for="confirm">Confirm password</label>
                    <div class="field">
                        <svg class="icon" aria-hidden="true"><use href="#i-lock"/></svg>
                        <input id="confirm" type="password" name="password_confirmation"
                               autocomplete="new-password" minlength="8" required>
                    </div>
                </div>
            </div>
            <p id="length" class="hint">Use at least 8 characters.</p>
            <button type="submit" class="btn">Create account <svg class="icon" aria-hidden="true"><use href="#i-next"/></svg></button>
        </form>
        <p class="alternate">Already registered? <a href="{{ route('login') }}">Sign in</a></p>
    @endsection
@endif
