{{-- Local short codes. Authority links and maintenance notes are in README.md. --}}
@php
    $dvPhones = [
        ['119', 'Police', 'Sri Lanka Police emergency service', 'shield'],
        ['1990', 'Ambulance', '1990 Suwa Seriya emergency ambulance service', 'ambulance'],
        ['110', 'Regional rescue', 'Regional emergency and rescue services. Colombo Municipal Council also lists this number for its fire service.', 'rescue'],
        ['117', 'Disaster helpline', 'Disaster Management Centre, Sri Lanka', 'siren'],
        ['105', 'Navy', 'Sri Lanka Navy maritime incident hotline', 'sea'],
        ['106', 'Coast Guard', 'Sri Lanka Coast Guard maritime incident hotline', 'sea'],
        ['109', 'Women & children', 'Police hotline to report abuse of women and children', 'shield'],
    ];
@endphp
<div class="dv-emergency" role="region" aria-labelledby="dv-emergency-title">
    <div class="dv-red">
        <div class="dv-headline">
            @include('dmeas-symbol',['dvIcon'=>'ring'])
            <div><h2 id="dv-emergency-title">Emergency</h2><span>Sri Lanka</span></div>
        </div>
        <div class="dv-line">
            @foreach(array_slice($dvPhones,0,4) as [$number,$service,$description,$icon])
                @include('dmeas-number')
            @endforeach
        </div>
    </div>
    <details class="dv-other">
        <summary>More numbers @include('dmeas-symbol',['dvIcon'=>'down'])</summary>
        <div class="dv-line">
            @foreach(array_slice($dvPhones,4) as [$number,$service,$description,$icon])
                @include('dmeas-number')
            @endforeach
        </div>
    </details>
    @foreach($dvPhones as [$number,$service,$description,$icon])
        <dialog id="dv-confirm-{{ $number }}" aria-labelledby="dv-num-{{ $number }}" aria-describedby="dv-help-{{ $number }} dv-rule-{{ $number }}">
            <div class="dv-dialog">
                <span class="dv-urgent">@include('dmeas-symbol',['dvIcon'=>'ring']) Real emergency number</span>
                <h2 id="dv-num-{{ $number }}">{{ $service }} · {{ $number }}</h2>
                <p id="dv-help-{{ $number }}">{{ $description }}</p>
                <p id="dv-rule-{{ $number }}">For emergencies in Sri Lanka only. During a drill, choose Cancel. This is a real phone number.</p>
                <div class="dv-dialog-actions">
                    <button type="button" data-dismiss autofocus>Cancel</button>
                    <a href="tel:{{ $number }}" aria-label="Call {{ $service }} on {{ $number }}">@include('dmeas-symbol',['dvIcon'=>'phone']) Call {{ $number }}</a>
                </div>
            </div>
        </dialog>
    @endforeach
    <noscript>For real emergencies only. Dial the number on your phone.</noscript>
</div>
