{{-- Keep this inside .dm-nav, after the communication and analytics includes.
     Only existing, server-authorised links are rearranged. --}}
<link rel="stylesheet" href="{{ asset('dmeas-mobile-nav.css') }}">
<button id="dm-more" type="button" hidden aria-haspopup="dialog"
        aria-expanded="false" aria-controls="dm-sheet"
        data-role="{{ $dmCode }}" data-keys="{{ implode(',', array_column($dmLinks, 3)) }}">
    <svg viewBox="0 0 24 24" width="23" height="23" fill="currentColor" aria-hidden="true">
        <circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/>
    </svg>
    <span>More</span><b id="dm-more-count" aria-hidden="true" hidden></b>
</button>
<dialog id="dm-sheet" aria-labelledby="dm-sheet-title">
    <div class="dm-sheet-head">
        <h2 id="dm-sheet-title">More</h2>
        <button type="button" id="dm-sheet-close" aria-label="Close navigation" autofocus>
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                <path d="M6 6l12 12M18 6 6 18"/>
            </svg>
        </button>
    </div>
    <div id="dm-sheet-links"></div>
</dialog>
<script src="{{ asset('dmeas-mobile-nav.js') }}" defer></script>
