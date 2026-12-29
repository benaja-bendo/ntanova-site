@use('App\Support\AdressesEcole')
@use('App\Enums\Publication')
@use('App\Support\Enseignement')
{{-- Un lieu de l'école : où en est sa page, et deux liens au plus. Tout le reste se fait depuis « Page publique ». --}}
@php
    $nomDuLieu = $site->displayName($sites);
    $ouverte = $enLigne->contains($site->id);
    $liens = array_filter(match (true) {
        $ouverte && in_array($site->id, $modifiables, true) => [['Gérer la page publique', AdressesEcole::maPage($site, $mandat)], $plusieurs ? ['Voir la page en ligne', $site->adressePublique().'/'] : null],
        $ouverte => [['Horaires et suivi', route('horaires.fiche', [$mandat, $site])], $plusieurs ? ['Voir la page en ligne', $site->adressePublique().'/'] : null],
        default => [$pagesProposees->has($site->id) ? ['Voir où en est la page', AdressesEcole::maPage($site, $mandat)] : null, ['Horaires et suivi', route('horaires.fiche', [$mandat, $site])]],
    });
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
    @if ($attentes[$site->id])
        <p class="indication">{{ Enseignement::nombre($attentes[$site->id], 'changement attend NTanova', 'changements attendent NTanova') }}</p>
    @endif
    <ul class="raccourcis">
        @foreach ($liens as [$libelle, $adresse])
            <li><a href="{{ $adresse }}" @if ($plusieurs) aria-label="{{ $libelle }} · {{ $nomDuLieu }}" @endif>{{ $libelle }}</a></li>
        @endforeach
    </ul>
</article>
