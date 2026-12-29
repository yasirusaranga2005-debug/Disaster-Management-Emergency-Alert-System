<button type="button" class="dv-number" aria-label="{{ $service }} {{ $number }} · Review before calling"
    data-number="{{ $number }}" aria-haspopup="dialog" aria-controls="dv-confirm-{{ $number }}" disabled>
    @include('dmeas-symbol',['dvIcon'=>$icon])
    <span><small>{{ $service }}</small><strong>{{ $number }}</strong></span>
    @include('dmeas-symbol',['dvIcon'=>'phone'])
</button>
