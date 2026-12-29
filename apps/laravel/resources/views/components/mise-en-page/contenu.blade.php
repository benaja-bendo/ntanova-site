@if (\App\Support\Demonstration::locale())
    <div class="simulation">Démonstration locale · Données fictives</div>
@endif
<main id="contenu" tabindex="-1">
    {{-- Ouvert depuis « À traiter » ou un dossier : le retour, au même filtre et sur la même ligne. --}}
    @if ($retour)
        <p class="retour-a-traiter"><a href="{{ $retour['adresse'] }}"><x-public.icone nom="retour"/>{{ $retour['libelle'] }}</a></p>
    @elseif ($cadre?->espace === 'admin' && ($place = \App\Support\Demandes\Place::portee(request())))
        <p class="retour-a-traiter"><a href="{{ $place->ligne() }}"><x-public.icone nom="retour"/>{{ $place->libelle() }}</a></p>
    @endif
    @unless ($public)
        @if (isset($entete))
            {{ $entete }}
        @elseif ($ecole)
            <header class="titre-ecole"><x-rond-ecole :ecole="$ecole"/><h1>{{ $titre }}</h1></header>
        @else
            <h1>{{ $titre }}</h1>
        @endif
    @endunless
    @if (session('status') && ! $public)
        <x-ui.message ton="succes" role="status">{{ __(session('status')) }}</x-ui.message>
    @endif
    {{-- Une décision administrative garde son alerte en tête. Dans les autres formulaires, le message du champ suffit. --}}
    @if (! $public && $errors->any())
        @if ($alerteEnTete || ! preg_match('/class="erreur"[^>]*>\s*'.preg_quote(e($errors->first()), '/').'\s*<\/p>/u', (string) $slot))
            <p class="erreur" role="alert">{{ $errors->first() }}</p>
        @endif
    @endif
    {{ $slot }}
</main>
