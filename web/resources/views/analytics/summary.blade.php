@php
    $t=$report['totals'];
    $daily=$report['daily'];
    $series=$report['series'];
    $peak=max(1,max(array_column($series,'reports')));
@endphp
@if(!$t['reports'])
    <div class="an-box an-empty"><h2>No reports match these filters</h2>
        <p>Change the dates or choose a wider area. Reset shows the current month and five previous months.</p>
    </div>
@else
<div class="an-cards">
    @foreach([
        ['All reports',$t['reports'],$t['pending'].' pending review','navy','M5 3h14v18H5ZM8 8h8M8 12h8M8 16h5'],
        ['Verified',$t['verified'],$t['closed'].' closed','teal','M4 12l5 5L20 6'],
        ['Open incidents',$t['open'],'Verified and not closed','amber','M12 5v8m0 3v2M3 20h18L12 3Z'],
        ['Rejected',$t['rejected'],'Excluded from response times','rose','M6 6l12 12M6 18 18 6']
    ] as [$title,$value,$note,$tone,$path])
        <div class="an-box an-kpi {{ $tone }}">
            <div class="an-row">{{ $title }}<svg width="27" height="27" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $path }}"/></svg></div>
            <strong>{{ number_format($value) }}</strong><small>{{ $note }}</small>
        </div>
    @endforeach
</div>
<div class="an-pair">
    <div class="an-box">
        <div class="an-row"><h2>Report trend</h2><small>{{ $daily?'Daily':'Monthly' }} · Sri Lanka time</small></div>
        <div class="an-legend"><span>Verified</span><span>Pending or rejected</span></div>
        <div class="an-plot" aria-label="Report counts by period">
            @foreach($series as $period=>$row)
                @php
                    $date=\Carbon\CarbonImmutable::parse($period.($daily?'':'-01'));
                    $label=$date->format($daily?'d M':'M y');
                    $caption=$label.' · '.$row['reports'].' reports · '.$row['verified'].' verified';
                    $height=136*$row['reports']/$peak;
                    $fill=136*$row['verified']/$peak;
                @endphp
                <div class="an-bar" title="{{ $caption }}">
                    <svg width="100%" height="164" role="img" aria-label="{{ $caption }}">
                        <rect x="14%" y="{{ 159-$height }}" width="72%" height="{{ $height }}" rx="3" fill="#c9dce9"/>
                        <rect x="14%" y="{{ 159-$fill }}" width="72%" height="{{ $fill }}" rx="3" fill="#16776f"/>
                        @if(count($series)<=13 || $row['reports'])
                        <text x="50%" y="{{ 153-$height }}" text-anchor="middle" fill="#203952" font-size="12">{{ $row['reports'] }}</text>
                        @endif
                    </svg>
                    <small>{{ $label }}</small>
                </div>
            @endforeach
        </div>
    </div>
    <div class="an-box">
        <div class="an-row"><h2>Disaster types</h2><small>Verified / reports</small></div>
        @foreach($report['categories'] as $name=>$row)
            <div class="an-rank"><div class="an-row"><span>{{ $name }}</span><b>{{ $row['verified'] }} / {{ $row['reports'] }}</b></div>
            <svg height="8" width="100%" aria-hidden="true">
                <rect width="100%" height="8" rx="4" fill="#edf2f6"/>
                <rect width="{{ 100*$row['reports']/$t['reports'] }}%" height="8" rx="4" fill="#c9dce9"/>
                <rect width="{{ 100*$row['verified']/$t['reports'] }}%" height="8" rx="4" fill="#16776f"/>
            </svg></div>
        @endforeach
    </div>
</div>
<div class="an-pair">
    <div class="an-box">
        <div class="an-row"><h2>Response time</h2><small>Mean from report</small></div>
        @foreach(['dispatch'=>'First team assignment','ack'=>'First responder acknowledgement','closure'=>'Incident closure'] as $key=>$label)
            @php($sample=$report['times'][$key])
            <div class="an-row an-metric"><div>{{ $label }}<small>{{ $sample['count'] }} of {{ $t['verified'] }} verified incidents</small></div>
                <strong>{{ $sample['minutes']===null ? 'No data' : number_format($sample['minutes'],1).' min' }}</strong></div>
        @endforeach
    </div>
    <div class="an-box">
        <h2>Team use</h2>
        @foreach(['Assignments'=>$t['assignments'],'Distinct teams'=>$report['teams'],'Still assigned'=>$report['active'],'Total time assigned'=>number_format($report['occupied'],1).' min'] as $name=>$value)
            <div class="an-row an-metric">{{ $name }}<b>{{ $value }}</b></div>
        @endforeach
    </div>
</div>
<div class="an-box an-districts">
    <div class="an-row"><h2>Districts</h2><small>{{ $t['zones'] }} confirmed zones · {{ $t['alerts'] }} local alert records</small></div>
    <div class="an-scroll" tabindex="0" role="region" aria-label="District counts">
        <table><thead><tr><th scope="col">District</th>
            @foreach(['Reports','Verified','Pending','Rejected','Open','Closed','Zones','Alerts','Assignments'] as $heading)
                <th scope="col">{{ $heading }}</th>
            @endforeach
        </tr></thead>
        <tbody>@foreach($report['districts'] as $name=>$row)
            <tr><th scope="row">{{ $name }}</th>@foreach($row as $count)<td>{{ number_format($count) }}</td>@endforeach</tr>
        @endforeach</tbody></table>
    </div>
</div>
<div class="an-box an-bottom">
    <h2>Severity</h2>
    <div class="an-levels">
        @foreach($report['levels'] as $level=>$row)
            <div><span>{{ $level }}</span><b>{{ $row['reports'] }}</b><small>{{ $row['verified'] }} verified</small></div>
        @endforeach
    </div>
</div>
<p class="an-notes">Dates use the original report time. Severity uses the officer’s decision when available. Open and closed incidents both count as verified. Each time average includes only incidents that reached that stage. Team minutes include ongoing assignments through the last check. Local alerts count saved deliveries, not views or unique people.</p>
@endif
