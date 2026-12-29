@use('App\Support\Enseignement')
@use('App\Actions\Pages\OffresPubliques')
@php
    $premieres = $formations->count() > OffresPubliques::BEAUCOUP ? $formations->take(6) : $formations;
    $suivantes = $formations->skip($premieres->count());
    // Un institut ou un centre de cours : la liste des formations dit déjà le niveau.
    $niveaux = $formations->isNotEmpty() && in_array(array_keys($cycles), [['superieur'], ['autre_formation']], true) ? [] : $cycles;
@endphp
<section id="cours">
    <div class="cours-tete">
        <h2>{{ $formations->isNotEmpty() ? ($niveaux ? 'Niveaux et formations' : 'Formations') : ($cycles ? 'Niveaux et classes' : 'Ce qu’on apprend') }}</h2>
        @if($diplomes)
            <div class="filtre-diplomes" role="group" aria-label="Filtrer par diplôme" hidden>
                <button type="button" aria-pressed="true" data-diplome="">Toutes <span>{{ $formations->count() }}</span></button>
                @foreach($diplomes as $code => $nombre)<button type="button" aria-pressed="false" data-diplome="{{ $code }}">{{ Enseignement::DIPLOMES[$code] }} <span>{{ $nombre }}</span></button>@endforeach
            </div>
        @endif
    </div>
    @if($niveaux)
        <ul class="niveaux-classes">
            @foreach($niveaux as $valeur => $libelle)
                <li>
                    <a href="{{ $cheminPage }}?classe={{ $valeur }}" @if($classe===$libelle) aria-current="true" @endif>{{ $libelle }}</a>
                    @if($siennes = array_filter($classes, fn ($code) => Str::startsWith($code, $valeur.'-'), ARRAY_FILTER_USE_KEY))
                        <span class="classes">@foreach($siennes as $code => $nomClasse)<a href="{{ $cheminPage }}?classe={{ $code }}" @if(($choix['classe'] ?? '')===$code) aria-current="true" @endif>{{ $nomClasse }}</a>@endforeach</span>
                    @endif
                </li>
            @endforeach
        </ul>
        @if(isset($cycles['lycee']) && $formations->where('cycle', 'lycee')->isEmpty())
            <p class="note">Lycée d’enseignement général : séries à confirmer auprès de l’établissement (généralement A, C ou D).</p>
        @endif
    @endif
    @if($formations->isNotEmpty())
        @if($suivantes->isNotEmpty())
            <div class="filtre-cours" hidden>
                <label class="hors-ecran" for="dans-les-cours">Rechercher parmi {{ $formations->count() }} formations</label>
                <x-public.icone nom="recherche"/>
                <input type="search" autocomplete="off" id="dans-les-cours" placeholder="Chercher parmi {{ $formations->count() }} formations">
            </div>
            <p class="note filtre-bilan" role="status"></p>
        @endif
        <div class="formations">
            @foreach($premieres as $formation)@include('fiche.formation', ['selectionnee' => false])@endforeach
        </div>
        @if($suivantes->isNotEmpty())
            <details class="formations-suite">
                <summary><span>Voir les {{ $formations->count() }} formations</span><span>Réduire la liste</span><x-public.icone nom="chevron"/></summary>
                <div class="formations">
                    @foreach($suivantes as $formation)@include('fiche.formation', ['selectionnee' => false])@endforeach
                </div>
            </details>
        @endif
        @if($mentionCommune)<p class="note">{{ $mentionCommune }}</p>@endif
    @elseif(!$cycles && !$site->curriculum_note)
        <p>Niveaux et formations à préciser.</p>
    @endif
    @if(!$niveaux && $classes)
        <p class="etiquette">Classes mentionnées sur cette page</p>
        <p class="classes">@foreach($classes as $code => $nomClasse)<a href="{{ $cheminPage }}?classe={{ $code }}" @if(($choix['classe'] ?? '')===$code) aria-current="true" @endif>{{ $nomClasse }}</a>@endforeach</p>
    @endif
    @if($site->teaching_languages)
        <p>Langues d’enseignement · {{ implode(', ', array_map(fn ($langue) => ucfirst(str_replace(['francais','autre'],['français','autre langue'],$langue)), $site->teaching_languages)) }}</p>
        @if($site->languages_declared_on && $site->languages_source)
            <p class="note">{{ $site->languages_source === 'ecole' ? 'D’après l’établissement' : 'D’après NTanova' }}, le {{ Enseignement::date($site->languages_declared_on) }}.</p>
        @endif
    @endif
    @if($site->shifts || $site->shifts_declared_on)
        <div class="horaires">
            <h3>Horaires du site</h3>
            <p data-horaires-servis="{{ implode(' ', $site->shifts) }}" data-version="{{ $site->page_version }}" data-numero="{{ $numero }}">{{ App\Models\PageProposal::libelle($site->shifts) }}</p>
            @if($site->shifts_declared_on && $site->shifts_source)
                <p class="note">{{ $site->shifts_source === 'ecole' ? 'D’après l’établissement' : 'D’après NTanova' }}, le {{ Enseignement::date($site->shifts_declared_on) }}.</p>
            @endif
        </div>
    @endif
</section>
@if(!$avecFrais)
    <p class="note">Demandez les frais à l’école.</p>
@else
    <section id="frais">
        <h2>Frais de scolarité</h2>
        @if(isset($rubriques['frais']))
            <x-public.accord section="frais" :numero="$numero" :rubrique="$rubriques['frais']"/>
            <p class="note">Publication autorisée le {{ Enseignement::date($rubriques['frais']['date']) }}.</p>
        @else
            @include('fiche.grille')
        @endif
    </section>
@endif
