@php $audit = $f['tab']==='activity'; @endphp
<div class="mo-row mo-head {{ $audit ? '' : 'mo-error' }}" aria-hidden="true">
    <span>Time</span>@if($audit)<span>Actor</span>@endif
    <span>{{ $audit ? 'Action' : 'Category' }}</span><span>{{ $audit ? 'Details' : 'Area' }}</span>
</div>
@forelse($page['items'] as $item)
    <div class="mo-row {{ $audit ? '' : 'mo-error' }}">
        <div class="mo-when">{{ $item['date'] }} <small>{{ $item['time'] }}</small></div>
        @if($audit)
            <div class="mo-actor">{{ $item['user'] }} @if($item['id'])<small>#{{ $item['id'] }}</small>@endif</div>
        @endif
        <div class="mo-what"><span class="{{ $item['warning'] ? 'mo-caution' : '' }}">{{ $item['action'] }}</span></div>
        <div class="mo-detail">{{ $item['detail'] ?: '—' }}<small>{{ $item['entry'] }}</small></div>
    </div>
@empty
    <div class="mo-empty"><b>No matching entries</b><p>Try a different date or clear the filters.</p></div>
@endforelse
<div class="mo-pages">
    <span>Page {{ $f['page'] }} · Newest first</span>
    @if($f['page']>1)<a href="{{ route('routing.monitor',array_replace($f,['page'=>$f['page']-1])) }}">Previous</a>@endif
    @if($page['more'] && $f['page']<100000)<a href="{{ route('routing.monitor',array_replace($f,['page'=>$f['page']+1])) }}">Next</a>@endif
</div>
