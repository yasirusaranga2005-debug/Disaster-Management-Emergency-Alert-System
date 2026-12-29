@php
    $fields = \App\Services\IncidentHistory::FIELDS;
    $time = fn($t)=>\App\Services\IncidentHistory::local($t);
@endphp
<div class="ih-box ih-summary">
    <div class="ih-line"><span class="ih-chip">{{ $report->status }}</span><span>{{ $report->category }} · {{ $report->district }}</span>
        <span class="ih-mark">{{ $version ? $version.' '.\Illuminate\Support\Str::plural('correction',$version) : 'Original only' }}</span>
    </div>
    <h1>{{ $current['title'] }}</h1>
    <span class="ih-ref">{{ $report->reference }}</span>
    <div class="ih-facts">
        <div><small>Reported</small>{{ $time($report->reported_at) }}</div>
        <div><small>Decision · Revision {{ $report->revision }}</small>{{ $report->decision }} · {{ $time($report->decided_at) }}</div>
        @if($report->decision==='Verified')
            <div><small>Confirmed severity &amp; radius</small>{{ $report->confirmed_severity }} · {{ number_format($report->radius_m) }} m</div>
        @endif
    </div>
</div>
<div class="ih-box">
    <div class="ih-row"><h2>Original report</h2><span class="ih-lock">Read only</span></div>
    <dl>
        @foreach($fields as $key=>$label)
            <div><dt>{{ $label }}</dt><dd class="ih-text">{{ $report->$key ?? 'Not supplied' }}</dd></div>
        @endforeach
        <div><dt>Reported severity</dt><dd>{{ $report->severity }}</dd></div>
        <div><dt>Coordinates</dt><dd>{{ $report->latitude }}, {{ $report->longitude }}</dd></div>
        <div><dt>Occurred</dt><dd>{{ $time($report->occurred_at) }}</dd></div>
        @if($files->isNotEmpty())
            <div><dt>Evidence</dt><dd class="ih-line">
                @foreach($files as $file)
                    <a target="_blank" rel="noopener noreferrer" href="{{ route('officer.reviews.evidence',['reference'=>$report->reference,'media'=>$file->id,'revision'=>$report->revision]) }}">{{ $file->mime_type==='video/mp4'?'Video':'Photo' }} {{ $loop->iteration }} ↗</a>
                @endforeach
            </dd></div>
        @endif
    </dl>
    <details id="ih-status">
        <summary>Status history ({{ count($states) }})</summary>
        @foreach($states as $event)<div class="ih-row ih-event"><span>{{ $event->status }}</span><small>{{ $time($event->recorded_at) }}</small></div>@endforeach
        @if($report->decision==='Rejected')<p>Rejection reason · {{ $report->reason }}</p>@endif
    </details>
</div>
@if($version)
    <div class="ih-box ih-latest">
        <h2>Latest corrections</h2>
        <p>Current wording in this file. The original submission and operational decisions are preserved.</p>
        <dl>
            @foreach($fields as $key=>$label)
                @if($current[$key]!==$report->$key)
                    <div><dt>{{ $label }}</dt><dd class="ih-text">{{ $current[$key] }}</dd></div>
                @endif
            @endforeach
        </dl>
        @if(!array_diff_assoc($current,['title'=>$report->title,'landmark'=>$report->landmark,'description'=>$report->description]))
            <p>The latest wording matches the original report.</p>
        @endif
    </div>
@endif
<div class="ih-box" id="ih-ledger">
    <div class="ih-row"><h2>Correction history ({{ $version }})</h2><small>Newest first</small></div>
    @forelse($history as $entry)
        @php $previous = $entry->previous ?? $report->{$entry->field_key}; @endphp
        <article>
            <div class="ih-row">
                <h3><span>#{{ $entry->sequence_no }}</span> {{ $fields[$entry->field_key] }}</h3>
                <small>{{ $time($entry->recorded_at) }}</small>
            </div>
            <p>{{ $entry->author }} · Officer #{{ $entry->officer_id }}</p>
            <dl>
                <div><dt>Before</dt><dd class="ih-text">{{ $previous ?? 'Not supplied' }}</dd></div>
                <div class="ih-after"><dt>After</dt><dd class="ih-text">{{ $entry->corrected_value }}</dd></div>
                <div><dt>Reason</dt><dd class="ih-text">{{ $entry->reason }}</dd></div>
            </dl>
        </article>
    @empty
        <p>No corrections have been added.</p>
    @endforelse
    @if($last>1)
        <div class="ih-pages">
            @if($page>1)<a href="{{ route('routing.history.show',['reference'=>$report->reference,'part'=>$page-1]+$filters) }}#ih-ledger">Newer</a>@endif
            <span>Page {{ $page }} of {{ $last }}</span>
            @if($page<$last)<a href="{{ route('routing.history.show',['reference'=>$report->reference,'part'=>$page+1]+$filters) }}#ih-ledger">Older</a>@endif
        </div>
    @endif
</div>
