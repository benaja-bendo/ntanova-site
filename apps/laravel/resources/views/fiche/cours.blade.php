@use('App\Support\Enseignement')
<section id="cours">
    <h2>Ce qu’on apprend</h2>
    @if($cycles)
        <ul class="cycles">
            @foreach($cycles as $valeur => $libelle)
                <li><a href="{{ $cheminPage }}?classe={{ $valeur }}" @if($classe===$libelle) aria-current="true" @endif>{{ $libelle }}</a></li>
            @endforeach
        </ul>
    @endif
    @if($classes)
        <h3>Classes mentionnées sur cette page</h3>
        <ul class="cycles">
            @foreach($classes as $code=>$nomClasse)
                <li><a href="{{ $cheminPage }}?classe={{ $code }}" @if(($choix['classe'] ?? '')===$code) aria-current="true" @endif>{{ $nomClasse }}</a></li>
            @endforeach
        </ul>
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
    @if($formations->isNotEmpty())
        @if($formations->count() > 8)
            <div class="filtre-cours" hidden>
                <label for="dans-les-cours">Rechercher parmi {{ $formations->count() }} formations</label>
                <input type="search" autocomplete="off" id="dans-les-cours" placeholder="Formation, domaine ou diplôme">
                <span role="status" class="note"></span>
                <button class="lien-icone" type="button" hidden>Effacer la recherche</button>
            </div>
        @endif
        @foreach($groupes as $domaine => $liste)
            <div class="groupe-cours">
                @if($groupes->count() > 1 || $liste->first()->domain_name)
                    <h3 class="domaine">{{ $domaine }}</h3>
                @endif
                @foreach($liste as $formation)
                    @include('fiche.formation', ['formation' => $formation, 'selectionnee' => false])
                @endforeach
            </div>
        @endforeach
    @elseif(!$cycles && !$site->curriculum_note)
        <p>Les niveaux et les formations restent à préciser pour cette adresse.</p>
    @endif
</section>
@if($avecFrais)
    <section id="frais">
        <h2>Frais de scolarité</h2>
        @if(isset($rubriques['frais']))
            <x-public.accord section="frais" :numero="$numero" :rubrique="$rubriques['frais']"/>
            <p class="note">Publication autorisée le {{ Enseignement::date($rubriques['frais']['date']) }}.</p>
        @else
            @foreach($frais as $tarif)
                <div class="tarif">
                    @if($tarif->program_id)<strong>{{ $formations->find($tarif->program_id)?->title }}</strong>@endif
                    <p>{{ \App\Actions\Pages\FraisPublics::lue($tarif->texte()) }}</p>
                    <p class="note">Publication autorisée le {{ Enseignement::date($tarif->confirmed_on) }}.</p>
                </div>
            @endforeach
        @endif
    </section>
@endif
