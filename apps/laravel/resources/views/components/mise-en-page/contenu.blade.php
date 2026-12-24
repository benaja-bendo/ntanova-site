@if (config('espaces.simulation') || (app()->isLocal() && ! config('annuaire.indexable')))
    <div class="simulation">Démonstration locale · Données fictives</div>
@endif
<main id="contenu" tabindex="-1">
    {{-- Ouvert depuis « À traiter » : le retour, au même filtre et sur la même ligne. --}}
    @if ($cadre?->espace === 'admin' && ($retour = \App\Support\Demandes\Place::portee(request())))
        <p class="retour-a-traiter"><a href="{{ $retour->ligne() }}"><x-public.icone nom="retour"/>À traiter</a></p>
    @endif
    @unless ($public)
        @if ($ecole)
            <header class="titre-ecole"><x-rond-ecole :ecole="$ecole"/><h1>{{ $titre }}</h1></header>
        @else
            <h1>{{ $titre }}</h1>
        @endif
    @endunless
    @if (session('status') && ! $public)
        <x-ui.message ton="succes" role="status">{{ __(session('status')) }}</x-ui.message>
    @endif
    @if (! $public && $errors->any())
        <p class="erreur" role="alert">{{ $errors->first() }}</p>
    @endif
    {{ $slot }}
</main>
