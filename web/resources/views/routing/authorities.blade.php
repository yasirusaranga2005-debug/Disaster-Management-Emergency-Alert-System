@extends('routing.panel')
@section('title', 'Authorities')
@section('intro', 'Connect each authority to a district, the disaster types it handles and the officers allowed to refer reports.')
@section('workspace')
<div class="split">
    <div id="ar-list">
        @fragment('list')
        <div id="ar-content" class="panel">
            @php
                $allRows = $items;
                $includingInactive = request()->boolean('include_inactive');
                $normalRows = $allRows->reject(static fn ($entry) => !$entry->active
                    && \App\Services\ExampleReview::flagged($entry->name));
                $omitted = $allRows->count() - $normalRows->count();
                $items = $includingInactive ? $allRows : $normalRows;
            @endphp
            <div class="row pad">
                <h2>Authority directory ({{ $items->count() }})</h2>
                @if($edit)<a href="{{ route('routing.authorities') }}">Add authority</a>@endif
            </div>
            @if($omitted)
                <div class="pad">
                    <a href="{{ route('routing.authorities', $includingInactive ? [] : ['include_inactive'=>1]) }}">
                        {{ $includingInactive ? 'Return to directory' : 'Show archived entries ('.$omitted.')' }}
                    </a>
                </div>
            @endif
            @forelse($items as $item)
                @php $ready = $item->active && $item->district_active && $item->categories && $item->officers; @endphp
                <article class="card">
                    <div class="row">
                        <h3>{{ $item->name }}</h3>
                        <span class="chip {{ $ready ? 'ok' : 'hold' }}">{{ !$item->active ? 'Inactive' : ($ready ? 'Active' : 'Check rules') }}</span>
                    </div>
                    <p class="hint muted">{{ $item->district }} · {{ $item->type }} @if($item->phone) · {{ $item->phone }} @endif</p>
                    <p class="muted">{{ collect($item->categories)->map(fn ($id) => $categories[$id])->sort()->implode(' · ') ?: 'No active types' }}</p>
                    <div class="row muted">
                        <span class="hint">Linked officers ({{ count($item->officers) }})</span>
                        <a id="edit-{{ $item->id }}" class="action" href="{{ route('routing.authorities', ['edit' => $item->id]) }}#ar-editor">Manage</a>
                    </div>
                </article>
            @empty
                @if($omitted)<p class="card">No other authorities to display.</p>@else
                <p class="card">No authorities yet. Add your first authority to start matching verified reports.</p>
                @endif
            @endforelse
        </div>
        @endfragment
    </div>
    <div class="editor panel pad" id="ar-editor">
        <h2>{{ $edit ? 'Manage authority' : 'Add authority' }}</h2>
        <form action="{{ route('routing.save') }}" method="post">
            @csrf
            @if($edit)
                <input type="hidden" name="authority_id" value="{{ $edit->id }}">
                <input type="hidden" name="version" value="{{ old('version', $edit->version) }}">
                <p class="muted"><strong>{{ $edit->name }}</strong></p>
                <p class="hint">{{ $edit->district }} · {{ $edit->type }}</p>
                <p class="hint muted">The name, type and district stay fixed to preserve past referrals.</p>
            @else
                <label for="ar-name">Authority name</label>
                <input id="ar-name" name="name" maxlength="150" value="{{ old('name') }}" required>
                <div class="half">
                    <div>
                        <label for="ar-district">District</label>
                        <select id="ar-district" name="district_id" required>
                            <option value="">Select district</option>
                            @foreach($districts as $district)
                                <option value="{{ $district->id }}" @selected(old('district_id') == $district->id)>{{ $district->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="ar-type">Authority type</label>
                        <input id="ar-type" name="type" placeholder="e.g. Rescue" maxlength="50" value="{{ old('type') }}" required>
                    </div>
                </div>
            @endif
            <div class="half">
                <div>
                    <label for="ar-phone">Phone (optional)</label>
                    <input type="tel" id="ar-phone" name="phone" maxlength="25" value="{{ old('phone',$edit?->phone) }}">
                </div>
                <div>
                    <label for="ar-active">Status</label>
                    <select id="ar-active" name="active">
                        <option value="1" @selected(old('active', $edit?->active ?? 1) == 1)>Active</option>
                        <option value="0" @selected(old('active', $edit?->active ?? 1) == 0)>Inactive</option>
                    </select>
                </div>
            </div>
            @php
                $selectedTypes = (array) old('categories', $errors->any() ? [] : ($edit?->categories ?? []));
                $selectedUsers = (array) old('officers', $errors->any() ? [] : ($edit?->officers ?? []));
            @endphp
            <fieldset>
                <legend>Disaster types</legend>
                <div class="checks">
                    @forelse($categories as $id => $label)
                        <label><input type="checkbox" name="categories[]" value="{{ $id }}" @checked(in_array($id,$selectedTypes))>{{ $label }}</label>
                    @empty
                        <p class="hint">No active disaster types.</p>
                    @endforelse
                </div>
            </fieldset>
            <fieldset>
                <legend>Government officers</legend>
                <div class="checks">
                    @forelse($officers as $id => $label)
                        <label><input type="checkbox" name="officers[]" value="{{ $id }}" @checked(in_array($id,$selectedUsers))>{{ $label }} · #{{ $id }}</label>
                    @empty
                        <p class="hint">Invite a government officer and complete email verification first.</p>
                    @endforelse
                </div>
            </fieldset>
            <p class="hint muted">An active authority needs at least one type and one verified officer.</p>
            <div class="row bottom">
                <button type="submit">{{ $edit ? 'Save changes' : 'Add authority' }}</button>
                @if($edit)<a href="{{ route('routing.authorities') }}">Cancel</a>@endif
            </div>
        </form>
    </div>
</div>
@endsection
