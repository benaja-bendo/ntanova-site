@use('App\Support\Enseignement')
@use('App\Actions\Recherche\ResultatPublic')
@php
    ['url'=>$url,'localite'=>$localite,'cycles'=>$cycles,'cyclePrecis'=>$cyclePrecis,'lien'=>$lien]=ResultatPublic::presenter($site,$criteres);
@endphp
<article class="resultat panneau" data-resultat="{{ $site->public_number }}" id="site-{{ $site->public_number }}">
    <a class="nom-public" href="{{ $url }}">
        @if($site->getAttribute('vignette'))
            <span class="rond-ecole avec-photo" aria-hidden="true">
                <img src="{{ route('annuaire.media', [$site->public_number, $site->getAttribute('vignette'), 'vignette']) }}" alt="" width="64" height="64" loading="lazy">
            </span>
        @else
            <x-rond-ecole :ecole="$site->institution"/>
        @endif
        <div>
            <h3>{{ $site->institution->name }}</h3>
            @if($localite)<p>{{ $localite }}</p>@endif
        </div>
        <span class="hors-ecran">École nº {{ $site->public_number }}</span>
    </a>
    <x-niveau :niveau="$niveaux[$site->id]->niveau"/>
    @if($criteres->texte->classe)
        <a class="cours-public" href="{{ $lien }}">Primaire · {{ strtoupper($criteres->texte->classe) }}<x-public.icone nom="fleche"/></a>
    @elseif($site->cours)
        @php
            $rythmes = array_intersect_key(Enseignement::RYTHMES,array_flip(json_decode($site->rythmes,true)));
        @endphp
        <a class="cours-public" href="{{ $lien }}">
            {{ $site->cours }}{{ $rythmes ? ' · '.implode(' · ',$rythmes) : '' }}
            @if($site->complet==='true') · Groupe complet @endif
            <x-public.icone nom="fleche"/>
        </a>
        @if($site->groupe)
            <div class="horaires-resultat">
                <strong>{{ $site->nom_groupe }}</strong>
                @foreach(json_decode($site->creneaux,true) as $creneau)
                    <p>{{ Enseignement::JOURS[$creneau['day']] }} de {{ str_replace(':',' h ',$creneau['start']) }} à {{ str_replace(':',' h ',$creneau['end']) }}</p>
                @endforeach
            </div>
        @endif
    @elseif($cyclePrecis)
        <a class="cours-public" href="{{ $lien }}">{{ $cycles[$cyclePrecis] }}<x-public.icone nom="fleche"/></a>
    @elseif($cycles)
        <p class="cycles-publics">{{ implode(' · ',$cycles) }}</p>
    @elseif($site->landmark)
        <p>{{ $site->landmark }}</p>
    @endif
    @if($site->latitude===null || $site->longitude===null)
        <p class="note">Adresse à préciser · Liste uniquement</p>
    @elseif($site->position_source!=='relais')
        <p class="note">Repère approximatif · Entrée à confirmer</p>
    @endif
    <div class="bas-resultat">
        <span class="note">{{ isset(Enseignement::TYPES[$site->statut]) ? Enseignement::TYPES[$site->statut].' · ' : '' }}nº {{ $site->public_number }}</span>
        <a href="{{ $url }}">Voir la fiche <x-public.icone nom="fleche"/></a>
    </div>
</article>
