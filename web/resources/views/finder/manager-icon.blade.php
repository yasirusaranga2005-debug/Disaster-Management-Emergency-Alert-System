<svg aria-hidden="true" focusable="false" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
    @switch($icon)
        @case('Hospital')
            <path d="M5 21V3h14v18M3 21h18M10 21v-5h4v5M9 9h6m-3-3v6"/>@break
        @case('Police')
            <path d="M12 2 4 5v6c0 5 4 9 8 11 4-2 8-6 8-11V5zM12 7l1.3 2.6 2.9.4-2.1 2 .5 2.9-2.6-1.4-2.6 1.4.5-2.9-2.1-2 2.9-.4z"/>@break
        @case('Fire & rescue')
            <path d="M12 22c5 0 8-3 8-8 0-3-1.4-5-3-7 0 2-1 3-2 4C15 7 13 4 10 2c.5 6-6 8-6 13 0 4 3.5 7 8 7ZM12 22c-4-1-4-4-1-8 0 2 4 3 4 5s-2 3-3 3Z"/>@break
        @case('Shelter')
            <path d="M2 11 12 3l10 8m-17-2v12h5v-7h4v7h5V9"/>@break
        @case('Supplies')
            <path d="m3 7 9-5 9 5v10l-9 5-9-5zM3 7l9 5 9-5m-9 5v10M7.5 4.5l9 5v4"/>@break
        @case('import')
            <path d="M12 15V3m-5 5 5-5 5 5M4 14v6h16v-6"/>@break
        @case('plus')
            <path d="M12 4v16M4 12h16"/>@break
        @case('search')
            <circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/>@break
        @case('edit')
            <path d="m4 16 12-12a2.8 2.8 0 0 1 4 4L8 20l-5 1zM14 6l4 4"/>@break
        @default
            <circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="4"/><path d="m6 6 3 3m6 6 3 3m0-12-3 3m-6 6-3 3"/>
    @endswitch
</svg>
