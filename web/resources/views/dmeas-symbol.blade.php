@php
    $dvDraw = [
        'ring'=>'M7 3H4a2 2 0 0 0-2 2c0 9 8 17 17 17a2 2 0 0 0 2-2v-3l-5-2-2 2A16 16 0 0 1 7 10l2-2zM14 3a8 8 0 0 1 7 7M14 7a4 4 0 0 1 3 3',
        'phone'=>'M7 3H4a2 2 0 0 0-2 2c0 9 8 17 17 17a2 2 0 0 0 2-2v-3l-5-2-2 2A16 16 0 0 1 7 10l2-2z',
        'shield'=>'m12 2 8 3v6q0 7-8 11-8-4-8-11V5z M12 7l1.1 2.5L16 10l-2 2 .5 3-2.5-1.5L9.5 15l.5-3-2-2 2.9-.5z',
        'ambulance'=>'M2 17V5H15V17H9m-4 0H2m13-9h4l3 5v4h-2m-5 0h1M6 10h5m-2.5-2.5v5M7 15a2.5 2.5 0 1 1-.01 0M18 15a2.5 2.5 0 1 1-.01 0',
        'rescue'=>'M12 2a10 10 0 1 0 .01 0M12 8a4 4 0 1 0 .01 0M5 5l4 4m6 6 4 4m0-14-4 4m-6 6-4 4',
        'siren'=>'M4 20h16v-3H4zM6 17v-4a6 6 0 1 1 12 0v4M12 2v2M4 5l2 2M20 5l-2 2M2 12h1m18 0h1M10 13q0-2 2-2',
        'sea'=>'M12 2v8M6 12V6h12v6m-13 5-2-5 9-3 9 3-2 5M2 20q3 2 5 0t5 0t5 0t5 0',
        'down'=>'m6 9 6 6 6-6',
        'right'=>'M4 12h16m-6-6 6 6-6 6',
        'up'=>'M5 19 19 5M6 5h13v13',
        'plus'=>'M12 5v14M5 12h14',
        'review'=>'M5 4h14v17H5z M9 2h6v4H9z M8 13l3 3 5-6',
        'hospital'=>'M3 21h18M5 21V4h14v17M9 21v-6h6v6M9 9h6m-3-3v6',
        'users'=>'M3 20v-2a5 5 0 0 1 5-5h2a5 5 0 0 1 5 5v2 M9 4a3 3 0 1 0 0 6 3 3 0 1 0 0-6 M16 4a3 3 0 0 1 0 6 M17 13q4 1 4 6',
        'person'=>'M3 21a9 7 0 0 1 18 0M12 3a4 4 0 1 0 .01 0',
        'track'=>'M12 2v5m0 10v5M2 12h5m10 0h5M12 4a8 8 0 1 1-.01 0M12 10a2 2 0 1 1-.01 0',
        'chat'=>'M3 4h18v13H9l-6 4zM7 9h10M7 13h7',
        'map'=>'M3 6l6-3 6 3 6-3v15l-6 3-6-3-6 3zM9 3v15M15 6v15',
        'activity'=>'M2 12h5l3-8 4 16 3-8h5',
        'routing'=>'M4 20v-7a6 6 0 0 1 6-6h10m-5-5 5 5-5 5M11 18h9m-3-3 3 3-3 3',
        'building'=>'M2 20h20M5 17v-7m5 7v-7m4 7v-7m5 7v-7M3 7l9-5 9 5z',
        'chart'=>'M3 3v18h18M8 16v-4m5 4V6m5 10V9',
        'ok'=>'M12 2a10 10 0 1 1-.01 0M7 12l3 3 7-7',
        'clock'=>'M12 2a10 10 0 1 1-.01 0M12 6v6l4 2',
    ];
@endphp
<svg width="22" height="22" viewBox="0 0 24 24" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" aria-hidden="true"><path d="{{ $dvDraw[$dvIcon] }}"/></svg>
