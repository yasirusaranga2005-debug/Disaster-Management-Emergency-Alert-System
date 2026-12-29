@if($case->zone_id)
    <p class="hint">
        Confirmed area · {{ number_format($case->radius_m) }} m radius
        @if($case->suggested_radius_m === null)
            · Manual review (no rule)
        @elseif((int) $case->suggested_radius_m !== (int) $case->radius_m)
            · Adjusted from {{ number_format($case->suggested_radius_m) }} m
        @else
            · Matches suggestion
        @endif
    </p>
@endif
@if($case->available->isEmpty() && $case->sent->isEmpty())
    <p class="explain">No active match for your account. Ask an administrator to check the district, disaster type and officer link.</p>
@endif
@foreach($case->sent as $record)
    <div class="row subrow">
        <div>
            <strong>{{ $record->name }}</strong>
            <p class="hint">{{ $record->auto_id ? 'Automatic referral' : 'Manual referral' }} · Internal record</p>
            @if($record->acknowledged_at)
                <p class="hint"><strong>Acknowledged</strong> · {{ $record->receiver_name }}
                    · {{ \Carbon\CarbonImmutable::parse($record->acknowledged_at, 'UTC')->setTimezone('Asia/Colombo')->format('d M Y, H:i') }}</p>
            @elseif(in_array($case->status, \App\Services\ResponseProgress::ROUTABLE, true))
                <p class="hint">Awaiting receipt</p>
            @else
                <p class="hint">No receipt recorded</p>
            @endif
        </div>
        <span class="chip ok">Recorded {{ \Carbon\CarbonImmutable::parse($record->routed_at, 'UTC')->setTimezone('Asia/Colombo')->format('d M Y, H:i') }}</span>
    </div>
@endforeach
@foreach($case->available as $authority)
    <div class="row subrow">
        <div>
            <strong>{{ $authority->name }}</strong>
            <p class="hint">{{ $authority->type }} · {{ $case->district }}</p>
        </div>
        <form method="post" action="{{ route('routing.store', $case->id) }}"
              data-referral="{{ $authority->name }}" data-reference="{{ $case->reference }}">
            @csrf
            <input type="hidden" name="authority_id" value="{{ $authority->id }}">
            <input type="hidden" name="version" value="{{ $authority->version }}">
            <button type="submit" id="refer-{{ $case->id }}-{{ $authority->id }}">Record referral</button>
        </form>
    </div>
@endforeach
@if($case->sent->isNotEmpty())
    <a class="ir-jump" href="{{ route('routing.assignments', ['q' => $case->reference]) }}">View team assignments for this incident →</a>
@endif