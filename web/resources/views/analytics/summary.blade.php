@php
    $t=$report['totals'];
    $w=$report['work'];
    $daily=$report['daily'];
    $series=$report['series'];
    $pct=static fn($a,$b)=>$b ? rtrim(rtrim(number_format(100*$a/$b,1), '0'),'.').'%' : '—';
    $top=static function(array $rows) {
        uasort($rows,static fn($x,$y)=>$y['reports']<=>$x['reports'] ?: $y['verified']<=>$x['verified']);
        return $rows;
    };
    $districts=$top($report['districts']);
    $types=$top($report['categories']);
    $levels=array_reverse($report['levels'],true);
    $sets=['districts'=>['Districts',$districts],'types'=>['Disaster types',$types],
        'severity'=>['Severity',$levels],'periods'=>[$daily?'Daily totals':'Monthly totals',$series]];
    $outcomes=['verified'=>'Verified','pending'=>'Pending','rejected'=>'Rejected'];
    $periods=[];
    foreach ($series as $period=>$values) {
        $date=\Carbon\CarbonImmutable::parse($period.($daily?'':'-01'));
        $periods[]=['label'=>$date->format($daily?'j M':'M y')] + $values;
    }
    $bars=static function(array $rows) {
        $items=[];
        foreach (array_slice($rows,0,6,true) as $name=>$row) $items[]=['label'=>(string)$name]+$row;
        return $items;
    };
@endphp
@if(!$t['reports'])
    <div class="an-box an-empty"><h2>No reports match these filters</h2>
        <p>Change the dates or choose a wider area. Reset shows the current month and five previous months.</p>
    </div>
@else
<div class="an-cards">
    @foreach([
        ['All reports',$t['reports'],count($districts).' district'.(count($districts)===1?'':'s').' · '.count($types).' disaster type'.(count($types)===1?'':'s'),'navy','M5 3h14v18H5ZM8 8h8M8 12h8M8 16h5'],
        ['Pending review',$t['pending'],$w['waiting_day'].' waiting 24h or more','amber','M12 7v5l3 2M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0'],
        ['Open incidents',$t['open'],$w['priority_open'].' high or critical','rose','M12 9v4m0 3v.2M3 20h18L12 3Z'],
        ['Closed',$t['closed'],$t['verified']?$pct($t['closed'],$t['verified']).' of verified incidents':'No verified incidents','teal','M5 12l5 5L20 6']
    ] as [$title,$value,$note,$tone,$path])
        <div class="an-box an-kpi {{ $tone }}">
            <div class="an-row">{{ $title }}<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $path }}"/></svg></div>
            <strong>{{ number_format($value) }}</strong><small>{{ $note }}</small>
        </div>
    @endforeach
</div>
<div id="an-fallback" class="an-note">Use the breakdown tables below for exact figures.</div>
<div class="an-pair ac-main">
    <div class="an-box ac-trend ac-visual">
        <div class="an-row">
            <h2>Report trend</h2>
            <div class="ac-tabs" role="group" aria-label="Trend measure">
                @foreach(['reports'=>'Reports','alerts'=>'Alerts','assignments'=>'Assignments'] as $key=>$label)
                <button type="button" data-measure="{{ $key }}" aria-pressed="{{ $key==='reports'?'true':'false' }}">{{ $label }}</button>
                @endforeach
            </div>
        </div>
        <div class="ac-key" id="ac-key">
            @foreach($outcomes as $key=>$value)<span class="ac-{{ $key }}">{{ $value }}</span>@endforeach
        </div>
        <div class="ac-frame"><canvas data-plot="trend" data-values="{{ json_encode($periods) }}" role="img" aria-label="Reports by period. Exact figures in the breakdown tables below."></canvas></div>
        <small class="ac-foot">{{ $daily?'Daily':'Monthly' }} · Grouped by original report date in Sri Lanka</small>
    </div>
    <div class="an-box ac-outcome">
        <h2>Review outcomes</h2>
        <div class="ac-outbody">
            <div class="ac-ring ac-visual">
                <canvas data-plot="outcome" data-values="{{ json_encode([$t['verified'],$t['pending'],$t['rejected']]) }}" aria-hidden="true"></canvas>
                <div><strong>{{ $pct($t['verified'],$t['reports']) }}</strong><small>verified</small></div>
            </div>
            <div class="ac-list">
                @foreach($outcomes as $key=>$value)
                    <div class="ac-line ac-{{ $key }}"><span>{{ $value }}</span><b>{{ number_format($t[$key]) }}</b><small>{{ $pct($t[$key],$t['reports']) }}</small></div>
                @endforeach
            </div>
        </div>
        <small class="ac-foot">{{ number_format($t['verified']+$t['rejected']) }} of {{ number_format($t['reports']) }} reports reviewed</small>
    </div>
</div>
<div class="an-pair ac-even ac-visual">
    @foreach(['districts','types'] as $group)
        @php([$name,$rows]=$sets[$group])
        <div class="an-box ac-rank">
            <div class="an-row"><h2>{{ $name }}</h2><small>{{ count($rows)>6?'Top 6 of '.count($rows):'All '.count($rows) }} · by reports</small></div>
            <div class="ac-key"><span class="ac-verified">Verified</span><span class="ac-other">Other reports</span></div>
            <div class="ac-frame"><canvas data-plot="{{ $group }}" data-values="{{ json_encode($bars($rows)) }}" role="img"
                aria-label="{{ $name }} by report count. Exact figures in the breakdown tables below."></canvas></div>
        </div>
    @endforeach
</div>
<div class="an-pair ac-even">
    <div class="an-box ac-levels">
        <div class="an-row"><h2>Severity</h2><small>All reports</small></div>
        <div class="ac-frame ac-visual"><canvas data-plot="severity" data-values="{{ json_encode($bars($levels)) }}" role="img" aria-label="Reports by severity. Exact figures in the breakdown tables below."></canvas></div>
        <small class="ac-foot">Confirmed severity when available, otherwise reported severity</small>
    </div>
    <div class="an-box ac-stages">
        <div class="an-row"><h2>Open incidents</h2><small>Current stage · {{ number_format($t['open']) }} total</small></div>
        @foreach($report['stages'] as $stage=>$n)
            <div class="ac-step"><span>{{ $stage }}</span><b>{{ number_format($n) }}</b>
                <div aria-hidden="true"><i style="width:{{ $t['open'] ? 100*$n/$t['open']:0 }}%"></i></div>
            </div>
        @endforeach
        <small class="ac-foot">Each open verified incident appears in one stage.</small>
    </div>
</div>
<div class="an-pair ac-even">
    <div class="an-box">
        <div class="an-row"><h2>Response time</h2><small>Mean from report</small></div>
        @foreach(['dispatch'=>'First team assignment','ack'=>'First responder acknowledgement','closure'=>'Incident closure'] as $key=>$label)
            @php($sample=$report['times'][$key])
            <div class="an-row an-metric"><div>{{ $label }}<small>{{ $sample['count'] }} of {{ $t['verified'] }} verified incidents</small></div>
                <strong>{{ $sample['minutes']===null ? 'No data' : number_format($sample['minutes'],1).' min' }}</strong></div>
        @endforeach
    </div>
    <div class="an-box ac-deploy">
        <div class="an-row"><h2>Team coverage</h2><small>Open incidents</small></div>
        <div class="ac-coverage"><strong>{{ $pct($w['with_team'],$t['open']) }}</strong> <span>{{ $w['with_team'] }} of {{ $t['open'] }} have a team assigned</span></div>
        <div class="an-row an-metric">Never assigned<b>{{ $w['never_assigned'] }}</b></div>
        <div class="an-row an-metric">All teams released<b>{{ $w['released_only'] }}</b></div>
        <small class="ac-foot">An incident can have several team assignments.</small>
    </div>
</div>
<div class="an-box ac-numbers">
    @foreach(['Confirmed zones'=>$t['zones'],'Local alert records'=>$t['alerts'],'Assignments'=>$t['assignments'],
              'Distinct teams'=>$report['teams'],'Still assigned'=>$report['active'],'Team minutes'=>$report['occupied']] as $label=>$value)
    <div><small>{{ $label }}</small><strong @if($label==='Team minutes') data-elapsed @endif>{{ number_format($value,$label==='Team minutes'?1:0) }}</strong></div>
    @endforeach
</div>
<div class="an-box an-districts ac-tables">
    <div class="an-row"><h2>Breakdown</h2><small>All matching reports</small></div>
    @foreach($sets as $group=>[$name,$rows])
    <details id="ac-table-{{ $group }}" @if($group==='districts') open @endif>
        <summary>{{ $name }} <small>{{ count($rows) }}</small></summary>
        <div class="an-scroll" tabindex="0" role="region" aria-label="{{ $name }} counts">
            <table><thead><tr><th scope="col">{{ ['districts'=>'District','types'=>'Disaster type','severity'=>'Severity','periods'=>'Period'][$group] }}</th>
                @foreach(['Reports','Verified','Pending','Rejected','Open','Closed','Zones','Alerts','Assignments'] as $heading)
                    <th scope="col">{{ $heading }}</th>
                @endforeach
            </tr></thead>
            <tbody>@foreach($rows as $label=>$row)
                <tr><th scope="row">{{ $label }}</th>@foreach($row as $count)<td>{{ number_format($count) }}</td>@endforeach</tr>
            @endforeach</tbody></table>
        </div>
    </details>
    @endforeach
</div>
<p class="an-notes">Dates use the original report time. Current outcomes include later decisions. Response averages include only incidents that reached each stage. Team minutes include ongoing assignments. Alerts count saved in-app records. A person can receive several alerts.</p>
@endif
