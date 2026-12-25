@use('App\Support\AdressesEcole')
@use('App\Enums\Publication')
@use('App\Enums\RubriquePublique')
@use('App\Support\Enseignement')
{{-- Un lieu de l'école : où en est sa page, et tous les gestes que cette personne a le droit d'y faire. --}}
@php
    $nomDuLieu = $site->displayName($sites);
    $ouverte = $enLigne->contains($site->id);
    $gerable = $ouverte && in_array($site->id, $modifiables, true);
    $precision = $precisions[$site->id];
    $cours = $suivis[$site->id];
    $liens = $gerable ? array_filter([
        ['Gérer ma page', AdressesEcole::maPage($site, $mandat)],
        ['Aperçu famille', AdressesEcole::apercuFamille($site, $mandat)],
        $directeur ? ['Confirmer la page', AdressesEcole::confirmer($site, $mandat)] : null,
        ['Formations', AdressesEcole::formations($site, $mandat)],
        ['Photos', AdressesEcole::rubrique($site, 'photos', $mandat)],
        ['Admissions', AdressesEcole::rubrique($site, 'admissions', $mandat)],
    ]) : array_filter([
        $pagesProposees->has($site->id) ? ['Voir où en est ma page', AdressesEcole::maPage($site, $mandat)] : null,
        ['Horaires et suivi', route('horaires.fiche', [$mandat, $site])],
    ]);
    foreach (RubriquePublique::cases() as $section) {
        if (in_array($site->id, $accords[$section->value], true)) {
            $liens[] = [$section->titre(), AdressesEcole::accords($site, $section, $mandat)];
        }
    }
@endphp
<article class="lieu-ecole">
    <header>
        @if ($plusieurs && $ouverte && $site->vignette)
            <img src="{{ route('annuaire.media', [$site->public_number, $site->vignette, 'apercu']) }}" alt="" width="56" height="56" loading="lazy">
        @endif
        <div>
            <h3>{{ $nomDuLieu }} <x-ui.etat :ton="$ouverte ? 'publie' : 'incomplet'">{{ $ouverte ? 'Page en ligne' : ($site->publication === Publication::Retiree ? 'Page retirée' : 'Page pas encore en ligne') }}</x-ui.etat></h3>
            @if ($plusieurs)
                <p class="indication">{{ implode(' · ', array_filter([$site->label ? implode(', ', array_unique(array_filter([$site->neighbourhood, $site->district, $site->city]))) : null, $site->public_number ? "nº\u{A0}".$site->public_number : null])) }}</p>
            @endif
        </div>
    </header>
    @if ($precision || $cours)
        <p class="indication">
            @if ($precision)<strong>{{ Enseignement::nombre($precision, 'précision attendue', 'précisions attendues') }} de votre école</strong> · @endif
            {{ Enseignement::nombre($cours, 'modification ou accord', 'modifications ou accords') }} en cours de suivi
        </p>
    @endif
    <ul class="raccourcis">
        @if ($plusieurs && $ouverte)<li><a href="{{ $site->adressePublique() }}/" aria-label="Voir ma page · {{ $nomDuLieu }}">Voir ma page</a></li>@endif
        @foreach ($liens as [$libelle, $adresse])
            <li><a href="{{ $adresse }}" @if ($plusieurs) aria-label="{{ $libelle }} · {{ $nomDuLieu }}" @endif>{{ $libelle }}</a></li>
        @endforeach
    </ul>
    <x-affiche-ecole :etat="$affiches[$site->id] ?? null" :site="$site"/>
</article>
