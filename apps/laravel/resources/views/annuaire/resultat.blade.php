@use('App\Support\Enseignement')
@use('App\Actions\Recherche\ResultatPublic')
@php
    ['url'=>$url,'localite'=>$localite,'cycles'=>$cycles,'cyclePrecis'=>$cyclePrecis,'lien'=>$lien,'embleme'=>$embleme,'logo'=>$logo]=ResultatPublic::presenter($site,$criteres);
    $precision = ResultatPublic::precision($site);
    $mention = $niveaux[$site->id]->niveau;
    $statut = Enseignement::TYPES[$site->statut] ?? null;
    $situe = in_array($precision['sorte'], ['releve','approximatif'], true);
@endphp
{{-- Une ligne par lieu : le nom ouvre la fiche, le cours ouvre ce cours, « Situer » ouvre la carte. « origine » : la recherche à garder. --}}
<article class="ligne-ecole" data-resultat="{{ $site->public_number }}" @if(!$situe) data-sans-point @endif id="site-{{ $site->public_number }}">
    {{-- Un seul repère : le logo de l’établissement, entier, sinon le dessin de sa famille. Les photos sont sur la fiche. --}}
    @if($logo)
        <span class="logo-ligne" aria-hidden="true"><img src="{{ $logo }}" alt="" width="52" height="52" loading="lazy"></span>
    @else
        <x-public.embleme :type="$embleme"/>
    @endif
    <div class="ligne-corps">
        <div class="nom-resultat">
            <h3><a href="{{ $url }}" aria-describedby="{{ $localite ? 'ou-'.$site->public_number.' ' : '' }}numero-{{ $site->public_number }}">{{ $site->institution->name }}</a></h3>
            <x-niveau :niveau="$mention" compact :precision="$niveaux[$site->id]->precision()"/>
        </div>
        @if($localite)<p class="ligne-lieu" id="ou-{{ $site->public_number }}"><x-public.icone nom="lieu"/>{{ $localite }}</p>@endif
        @if($criteres->texte->classe)
            <a class="cours-public" href="{{ $lien }}">Primaire · {{ strtoupper($criteres->texte->classe) }}<x-public.icone nom="chevron"/></a>
        @elseif($site->cours)
            @php
                $rythmes = array_intersect_key(Enseignement::RYTHMES,array_flip(json_decode($site->rythmes,true)));
            @endphp
            <a class="cours-public" href="{{ $lien }}">
                {{ $site->cours }}{{ $rythmes ? ' · '.implode(' · ',$rythmes) : '' }}
                @if($site->complet==='true') · Groupe complet @endif
                <x-public.icone nom="chevron"/>
            </a>
            @if($site->groupe)
                <p class="ligne-groupe"><strong>{{ $site->nom_groupe }}</strong>
                    @foreach(json_decode($site->creneaux,true) as $creneau)
                        <span>{{ Enseignement::JOURS[$creneau['day']] }} de {{ str_replace(':',' h ',$creneau['start']) }} à {{ str_replace(':',' h ',$creneau['end']) }}</span>
                    @endforeach
                </p>
            @endif
        @elseif($cyclePrecis)
            <a class="cours-public" href="{{ $lien }}">{{ $cycles[$cyclePrecis] }}<x-public.icone nom="chevron"/></a>
        @endif
        @php($faits = array_filter([! $criteres->texte->classe && ! $site->cours && ! $cyclePrecis ? implode(' · ', $cycles) : null, $statut, ! $cycles && ! $site->cours ? $site->landmark : null]))
        @if($faits)<p>{{ implode(' · ', $faits) }}</p>@endif
        <span class="hors-ecran" id="numero-{{ $site->public_number }}">nº {{ $site->public_number }}</span>
        @if($precision['sorte'] === 'releve')
            <span class="hors-ecran">{{ $precision['texte'] }}</span>
        @else
            <p class="ligne-mentions a-preciser"><x-public.icone nom="alerte"/>{{ $precision['texte'] }}</p>
        @endif
    </div>
    @if($situe && $origine)
        <a class="situer" data-situer href="{{ $origine->enVue('carte', $sites->currentPage(), (string) $site->public_number) }}"><x-public.icone nom="carte"/><span>Situer</span><span class="hors-ecran"> {{ $site->institution->name }}</span></a>
    @endif
</article>
