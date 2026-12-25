@if (config('espaces.simulation') || (app()->isLocal() && ! config('annuaire.indexable')))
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
    {{-- Un prix ou une heure se corrige sur place : le message se lit près du champ, une seule fois. --}}
    @if (! $public && $errors->any() && ! \Illuminate\Support\Str::startsWith($errors->keys()[0], ['prix.', 'plages.']))
        <p class="erreur" role="alert">{{ $errors->first() }}</p>
    @endif
    {{ $slot }}
</main>
