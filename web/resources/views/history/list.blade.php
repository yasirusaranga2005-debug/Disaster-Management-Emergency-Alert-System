<nav class="ih-tabs" aria-label="Filter history">
    @foreach(\App\Services\IncidentHistory::FILTERS as $key=>$label)
        <a href="{{ route('routing.history.index',['box'=>$key,'q'=>$filters['q']]) }}"
            @if($filters['box']===$key) aria-current="page" @endif>{{ $label }} <b>{{ $counts[$key] }}</b></a>
    @endforeach
</nav>
<div class="ih-row ih-hint"><span>Newest reports first</span><span>Corrected reports also appear under their current status.</span></div>
@forelse($records as $item)
    @php $archived = in_array($item->status,['Closed','Rejected'],true); @endphp
    <a class="ih-box ih-entry {{ $archived ? 'ih-old' : '' }}"
       href="{{ route('routing.history.show',['reference'=>$item->reference]+$filters) }}">
        <div>
            <div class="ih-line"><span class="ih-chip">{{ $item->status }}</span>
                <span>{{ $item->category }} · {{ $item->district }}</span></div>
            <h2>{{ $item->latest_title ?? $item->title }}</h2>
            <span class="ih-ref">{{ $item->reference }}</span>
            @if($item->latest_title !== null)<p>Original title · {{ $item->title }}</p>@endif
        </div>
        <div class="ih-side">
            <span class="{{ $item->editions ? 'ih-mark' : 'ih-hint' }}">{{ $item->editions ? $item->editions.' '.\Illuminate\Support\Str::plural('correction',$item->editions) : 'Original only' }}</span>
            <small>Reported {{ \App\Services\IncidentHistory::local($item->reported_at) }}</small>
            <span class="ih-go">View record →</span>
        </div>
    </a>
@empty
    <div class="ih-box ih-empty">
        <h2>No matching reports</h2>
        <p>Try a different filter or check the reference. Reports awaiting a decision are in Review reports.</p>
        <a href="{{ route('officer.reviews.index') }}">Review reports</a>
    </div>
@endforelse
<div class="ih-pages">
    @if($page>1)<a href="{{ route('routing.history.index',['page'=>$page-1]+$filters) }}">Previous</a>@endif
    <span>Page {{ $page }} of {{ $last }}</span>
    @if($page<$last)<a href="{{ route('routing.history.index',['page'=>$page+1]+$filters) }}">Next</a>@endif
</div>
