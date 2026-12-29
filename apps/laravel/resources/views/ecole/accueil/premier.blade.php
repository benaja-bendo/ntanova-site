@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Support\AdressesEcole')
@use('App\Support\Enseignement')
{{-- Une seule chose à faire en premier, choisie par AccueilEcole. Sans rien qui attend, l'entrée utile à cette personne. --}}
<section class="geste-premier" aria-labelledby="titre-premier" data-geste="{{ $prioritaire['genre'] ?? 'a-jour' }}">
    @if ($prioritaire)
        <p><x-ui.etat>{{ $prioritaire['etiquette'] }}</x-ui.etat></p>
        @if ($plusieurs && $prioritaire['lieu'])
            <p class="geste-lieu"><x-public.icone nom="lieu"/>{{ $prioritaire['lieu']->displayName($sites) }}</p>
        @endif
        <h2 id="titre-premier">{{ $prioritaire['titre'] }}</h2>
        @if ($prioritaire['motif'])
            <p class="geste-motif">{{ $prioritaire['motif'] }}</p>
        @endif
        <p>{{ $prioritaire['phrase'] }}</p>
        <p><x-ui.bouton href="{{ $prioritaire['adresse'] }}">{{ $prioritaire['bouton'] }}</x-ui.bouton></p>
    @else
        @php($attendent = $attentes->sum())
        @if ($attendent)
            {{-- « Tout est à jour » serait faux : les familles ne lisent pas encore ces changements. --}}
            <p><x-ui.etat>{{ Enseignement::nombre($attendent, 'changement attend NTanova', 'changements attendent NTanova') }}</x-ui.etat></p>
        @else
            <p><x-ui.etat ton="publie">Tout est à jour</x-ui.etat></p>
        @endif
        <h2 id="titre-premier">Rien n’attend votre réponse</h2>
        @if ($attendent)
            @php($enAttente = $sites->filter(fn ($site) => $attentes[$site->id] > 0))
            @if ($enVerification)<p>{{ DesaccordOuvert::POUR_ECOLE }}</p>@endif
            <p>{{ $attendent === 1 ? 'Les familles ne le lisent pas encore' : 'Les familles ne les lisent pas encore' }} sur votre page.</p>
            <p>
                @foreach ($enAttente as $lieu)
                    <x-ui.bouton href="{{ $enLigne->contains($lieu->id) && in_array($lieu->id, $modifiables, true) ? AdressesEcole::maPage($lieu, $mandat).'#suivi' : route('horaires.fiche', [$mandat, $lieu]) }}" second>{{ $attentes[$lieu->id] > 1 ? 'Voir où en sont ces changements' : 'Voir où en est ce changement' }}{{ $plusieurs ? ' · '.$lieu->displayName($sites) : '' }}</x-ui.bouton>
                @endforeach
            </p>
        @elseif ($modifiable = $sites->first(fn ($site) => $enLigne->contains($site->id) && in_array($site->id, $modifiables, true)))
            <p>Une nouveauté à l’école ? Dites-la aux familles sur votre page.</p>
            @if ($plusieurs)
                <p><x-ui.bouton href="#titre-page" second>Choisir le lieu à mettre à jour</x-ui.bouton></p>
            @else
                <p><x-ui.bouton href="{{ AdressesEcole::maPage($modifiable, $mandat) }}">Gérer la page publique</x-ui.bouton></p>
            @endif
        @elseif ($peutQuestions)
            <p>Les prochaines questions des familles arriveront ici.</p>
        @endif
    @endif
</section>
