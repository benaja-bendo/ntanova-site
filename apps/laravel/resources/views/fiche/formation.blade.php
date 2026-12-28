@use('App\Actions\Pages\OffresPubliques')
@use('App\Support\Enseignement')
@php
    // Un aperçu dit les mêmes mots que la page, sans lien vers ce qui n'est pas encore en ligne.
    $sansLien ??= false;
    $code = $formation->public_code;
    $lien = $cheminPage.'?formation='.$code;
    $descriptif = Enseignement::details($formation);
    $seances = $selectionnee && $groupe ? collect([$groupe]) : $sessions[$code];
@endphp
<div class="formation" data-offre="{{ $code }}" data-revision="{{ $formation->revision }}" @unless($selectionnee) data-formation data-diplome="{{ $formation->diploma }}" @endunless>
    <div>
        @if($selectionnee)
            <h2>{{ $formation->title }}</h2>
        @else
            <h3>@if($sansLien){{ $formation->title }}@else<a href="{{ $lien }}">{{ $formation->title }}</a>@endif</h3>
        @endif
        @if($formation->domain_name)<p class="domaine">{{ $formation->domain_name }}</p>@endif
        @if($descriptif)<p>{{ implode(' · ', $descriptif) }}</p>@endif
        @if($formation->admission_level || $formation->selection || $formation->diploma_issuer)
            <p class="note">{{ implode(' · ', array_filter([$formation->admission_level, Enseignement::SELECTION[$formation->selection] ?? null, $formation->diploma_issuer ? 'Diplôme délivré par '.$formation->diploma_issuer : null])) }}</p>
        @endif
        @if($formation->application_fee_xaf !== null && $formation->application_fee_confirmed_on)
            <p>Frais de dossier de {{ \App\Actions\Pages\FraisPublics::argent($formation->application_fee_xaf) }} <span class="note">· accord du {{ Enseignement::date($formation->application_fee_confirmed_on) }}</span></p>
        @endif
        @if(($mention = OffresPubliques::mention($formation)) && ($selectionnee || !($mentionCommune ?? null)))<p class="note">{{ $mention }}</p>@endif
        @foreach($seances as $session)
            <div class="seance" data-groupe="{{ $session['code'] }}">
                @if($sansLien)<strong>{{ $session['title'] }}</strong>@else<a href="{{ $lien }}&amp;groupe={{ $session['code'] }}">{{ $session['title'] }}</a>@endif
                @if($session['full'] ?? false)<span class="complet">Groupe complet</span>@endif
                @if($debut = Enseignement::debutGroupe($session))
                    <p>{{ $debut }}</p>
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
    @unless($selectionnee || $sansLien)<x-public.icone nom="chevron"/>@endunless
</div>
