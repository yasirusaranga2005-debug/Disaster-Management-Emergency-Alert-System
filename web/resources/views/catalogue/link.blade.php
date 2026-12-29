@if($dmStaff)
    <a id="cat-link" href="{{ route('routing.catalogue.index') }}" @if(request()->routeIs('routing.catalogue.*')) aria-current="page" @endif>
        <svg width="21" height="21" viewBox="0 0 24 24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" fill="none" aria-hidden="true">
            <path d="M4 5h16v15H4zM8 3v4m8-4v4M8 11h8M8 15h5"/>
        </svg>
        <span class="dm-full">Reporting lists</span><span class="dm-short">Lists</span>
    </a>
@endif
