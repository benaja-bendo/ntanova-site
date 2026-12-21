@props(['site', 'logo' => null, 'cycles' => []])
@php
    $ecole = $site->institution;
    $sigle = $ecole->acronym;
@endphp
@if($logo)
    <span class="rond-ecole avec-logo" aria-hidden="true">
        <img src="{{ route('annuaire.media', [$site->public_number, $logo->public_code, 'apercu']) }}" alt="" width="90" height="90">
    </span>
@elseif($ecole->emblem === 'pirogue' || ($ecole->brand_colour && !$sigle))
    <x-rond-ecole :ecole="$ecole"/>
@else
    <span aria-hidden="true" class="rond-ecole" data-niveau="{{ $sigle ? 'sigle' : App\Support\Enseignement::niveau($cycles) }}">
        <x-public.icone nom="ecole"/>
        @if($sigle && mb_strlen($sigle) <= 8)<b>{{ $sigle }}</b>@endif
    </span>
@endif
