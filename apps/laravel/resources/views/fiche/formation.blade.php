@use('App\Support\Enseignement')
@php
    // Un aperçu dit les mêmes mots que la page, sans lien vers ce qui n'est pas encore en ligne.
    $sansLien ??= false;
    $code = $formation->public_code;
    $lien = $cheminPage.'?formation='.$code;
    $descriptif = Enseignement::details($formation);
    $seances = $selectionnee && $groupe ? collect([$groupe]) : $sessions[$code];
@endphp
<div class="formation" data-offre="{{ $code }}" data-revision="{{ $formation->revision }}" @unless($selectionnee) data-formation @endunless>
    <div>
        @if($selectionnee)
            <h2>{{ $formation->title }}</h2>
        @else
            <h3>@if($sansLien){{ $formation->title }}@else<a href="{{ $lien }}">{{ $formation->title }}</a>@endif</h3>
        @endif
        @if($descriptif)<p>{{ implode(' · ', $descriptif) }}</p>@endif
        @if($formation->admission_level || $formation->selection || $formation->diploma_issuer)
            <p class="note">{{ implode(' · ', array_filter([$formation->admission_level, Enseignement::SELECTION[$formation->selection] ?? null, $formation->diploma_issuer ? 'Diplôme délivré par '.$formation->diploma_issuer : null])) }}</p>
        @endif
        @if($formation->application_fee_xaf !== null && $formation->application_fee_confirmed_on)
            <p>Frais de dossier de {{ number_format($formation->application_fee_xaf, 0, ',', ' ') }} FCFA <span class="note">· accord du {{ Enseignement::date($formation->application_fee_confirmed_on) }}</span></p>
        @endif
        @if($formation->details_declared_on)<p class="note">{{ Enseignement::provenance($formation->source) }}, le {{ Enseignement::date($formation->details_declared_on) }}</p>@endif
        @foreach($seances as $session)
            <div class="seance" data-groupe="{{ $session['code'] }}">
                @if($sansLien)<strong>{{ $session['title'] }}</strong>@else<a href="{{ $lien }}&amp;groupe={{ $session['code'] }}">{{ $session['title'] }}</a>@endif
                @if($session['full'] ?? false)<span class="complet">Groupe complet</span>@endif
                @if(!empty($session['starts_on']))
                    <p>{{ $session['starts_on'] > now('Africa/Brazzaville')->toDateString() ? 'Début prévu le' : 'Début le' }} {{ Enseignement::date($session['starts_on']) }}</p>
                @endif
                @forelse($session['slots'] ?? [] as $creneau)
                    <p>{{ Enseignement::JOURS[$creneau['day']] }} de {{ str_replace(':',' h ',$creneau['start']) }} à {{ str_replace(':',' h ',$creneau['end']) }}</p>
                @empty
                    <p>Horaires à confirmer avec l’établissement.</p>
                @endforelse
                @if(!empty($session['checked_on']))<p class="note">{{ isset($session['source']) ? Enseignement::provenance($session['source']).', le' : 'Renseignements du' }} {{ Enseignement::date($session['checked_on']) }}</p>@endif
            </div>
        @endforeach
        @if($selectionnee)
            @if(!$seances->count())<p>Demandez les jours de cours et les heures exactes.</p>@endif
            @unless($groupe['full'] ?? false)<p class="note">Confirmez les dates et les places avant de vous déplacer.</p>@endunless
        @endif
    </div>
    @unless($selectionnee || $sansLien)
        <a class="lien-icone choisir" aria-label="Voir et partager {{ $formation->title }}" href="{{ $lien }}">Voir <x-public.icone nom="fleche"/></a>
    @endunless
</div>
