@php
    $h = $health;
    $db = $h['stale'] ? ($h['lastTime'] ? 'Stale' : 'Waiting') : ($h['dbOK'] ? 'Online' : 'Failed');
    $metrics = [
        ['Web service',$h['state'],$h['http'] === null ? 'No response time' : $h['http'].' ms · HTTP request','M3 12h5l3-8 3 16 3-8h4'],
        ['Database',$db,$h['db'] === null ? 'No query time' : $h['db'].' ms · Database check','M4 6a8 3 0 1 0 16 0 8 3 0 1 0-16 0v12a8 3 0 0 0 16 0V6M4 12a8 3 0 0 0 16 0'],
        ['Failed sign-ins',$h['failed'],'Today','M5 11h14v10H5zM8 11V7a4 4 0 0 1 8 0v4M12 15v2'],
        ['System errors',$h['errors'],'Today · Operational errors','M12 3 2 21h20L12 3ZM12 10v4m0 3v1'],
    ];
@endphp
<div class="mo-grid">
    @foreach($metrics as [$name,$value,$hint,$icon])
        <div class="mo-box mo-stat">
            <div><span>{{ $name }}</span><svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" stroke="currentColor" fill="none" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="{{ $icon }}"/></svg></div>
            <strong class="{{ $value === 'Online' ? 'mo-good' : (in_array($value,['Stale','Waiting'],true) ? 'mo-muted' : ($value ? 'mo-bad' : '')) }}">{{ $value }}</strong>
            <small>{{ $hint }}</small>
        </div>
    @endforeach
</div>
<div class="mo-box mo-strip">
    <div class="mo-top">
        <h2>Last 60 minutes</h2>
        <span>{{ $h['good'] }} passed · {{ $h['count']-$h['good'] }} failed · {{ 60-$h['count'] }} missing</span>
    </div>
    <div class="mo-bars" aria-hidden="true">
        @foreach($h['bars'] as $bar)
            <i title="{{ $bar['at'] }} · {{ $bar['state'] === 'No sample' ? 'No reading' : $bar['state'] }}" class="{{ $bar['state']==='Passed' ? 'mo-ok' : ($bar['state']==='No sample' ? 'mo-missing' : 'mo-down') }}"></i>
        @endforeach
    </div>
    <div class="mo-top mo-key">
        <div><span><i class="mo-ok"></i>Passed</span><span><i class="mo-down"></i>Failed</span><span><i class="mo-missing"></i>No reading</span></div>
        <span>{{ $h['lastTime'] ? 'Last check '.$h['lastTime'] : 'Waiting for first check' }} · Every minute</span>
    </div>
    @if($h['stale'])
        <p class="mo-note">Check the scheduler and APP_URL. Missing readings cannot confirm a service outage.</p>
    @elseif($h['state']!=='Online')
        <p class="mo-note">The scheduled probe could not confirm the web service. Check the server and APP_URL.</p>
    @endif
</div>
