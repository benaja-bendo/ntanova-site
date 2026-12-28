@use('App\Actions\Pages\PresenterSite')
{{-- Ce qu'une famille lit sur la page publique. Le même contenu sert l'aperçu et la page que l'école doit confirmer. --}}
<header>
    <h2 class="mt-0">{{ $nom }}</h2>
    @if ($site->label && $site->label !== $nom)<p><strong>{{ $site->label }}</strong></p>@endif
    <p class="indication">{{ implode(' · ', array_filter([$lieu, $type])) }}</p>
    @if ($resume)<p>{{ $resume }}</p>@endif
    <p><x-niveau :niveau="$niveau->niveau"/> <span class="indication">{{ $niveau->precision() }}</span></p>
    @if ($niveau->ligneDeVisite())<p class="indication">{{ $niveau->ligneDeVisite() }}</p>@endif
</header>

@if ($detail || $classe)
    <div class="choix-recu">
        <p class="etiquette">Sélection prévisualisée</p>
        @if ($detail)
            @include('fiche.formation', ['formation' => $detail, 'selectionnee' => true])
        @else
            <h3>{{ $classe }}</h3>
        @endif
    </div>
@endif

@if ($couverture && $estPubliee)
    <p><img src="{{ route('annuaire.media', [$numero, $couverture->public_code, 'apercu']) }}" alt="{{ $couverture->alt_text ?: $nom }}" width="360"></p>
@endif

@if ($telephone)
    <p><strong>{{ ($horsLigne ?? false) ? 'Téléphone' : 'Téléphone affiché' }} :</strong> {{ $telephone }} — <span class="indication">{{ $sourceTelephone }}</span></p>
@else
    <p class="indication">{{ $sansContact ? PresenterSite::SANS_CONTACT : 'Aucun numéro public affiché.' }}</p>
@endif
{{-- Une note de travail : l'école qui lit sa page avant sa mise en ligne n'y voit que ce que liront les familles. --}}
@unless ($horsLigne ?? false)<p class="indication">Premier bouton en haut de la page : « {{ PresenterSite::ACTIONS[$premiereAction] }} ».</p>@endunless

@php($avecFrais = isset($rubriques['frais']) || $grille)
@include('fiche.cours')
@include('fiche.renseignements')
@include('fiche.galerie')
@include('fiche.questions')
<aside>@include('fiche.lieu')</aside>
