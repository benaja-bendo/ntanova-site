<x-layouts.espace titre="Retirer ma proposition · {{ $page->nom }}">
    <x-slot:entete>
        <form method="post" action="{{ route('deconnexion') }}">
            @csrf
            <button type="submit" class="espace-lien">Se déconnecter</button>
        </form>
    </x-slot:entete>

    <h1>Retirer ma proposition&nbsp;?</h1>
    <p><strong>{{ $page->ecole }}</strong> · {{ $page->nom }}</p>

    <section class="espace-bloc espace-proposition" aria-labelledby="concernee">
        <h2 id="concernee">La proposition concernée</h2>
        <dl class="espace-fiche">
            <dt>En vigueur sur la fiche</dt>
            <dd>{{ \App\Metier\Acces\Horaire::enClair($page->horaires) }}</dd>
            <dt>Horaires proposés</dt>
            <dd>{{ \App\Metier\Acces\Horaire::enClair($proposition->propose) }}</dd>
            <dt>Envoyée le</dt>
            <dd>{{ $proposition->envoyeeLe->court() }}</dd>
            <dt>Où en est-elle</dt>
            <dd>{{ $proposition->libelleDuStatut() }}</dd>
        </dl>
    </section>

    <p>NTanova ne relira pas une proposition retirée. Les horaires en vigueur ne changent pas, et vous pourrez en envoyer une nouvelle.</p>
    <form method="post" action="{{ route('horaires.retirer', ['site' => $page->site, 'proposition' => $proposition->id]) }}" class="espace-formulaire">
        @csrf
        <input type="hidden" name="retrait" value="{{ $retrait }}">
        <button type="submit" class="espace-refus">Oui, retirer</button>
    </form>
    <p><a href="{{ route('horaires.site', ['site' => $page->site]) }}">Garder ma proposition</a></p>
</x-layouts.espace>
