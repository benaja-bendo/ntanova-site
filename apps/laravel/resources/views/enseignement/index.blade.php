<x-mise-en-page titre="Mes cours">
    @foreach ($affectations as $cours)
        @php($ouvert = $cours->ouvert())
        <article class="dossier cours" id="cours-{{ $cours->id }}">
            <h2>{{ $cours->subject }}</h2>
            <p>{{ $cours->groupe->libelle() }} · {{ $cours->groupe->campus->institution->name }} · {{ $cours->groupe->campus->nomEtVille() }}</p>
            @if ($cours->invitationDisponible())
                <p>La direction de l’école vous propose ce cours. Répondez avant le {{ $cours->invitation_expires_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}.</p>
                @include('enseignement.detail')
                <form method="post" action="{{ route('enseignement.repondre',$cours) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $cours->revision }}">
                    <button name="geste" value="accepter">Accepter ce cours</button>
                </form>
            @elseif ($ouvert)
                @isset ($aPointer[$cours->id])
                    <p>{{ $aPointer[$cours->id] === 0 ? 'L’appel d’aujourd’hui est fait.' : 'Appel d’aujourd’hui : '.\App\Support\Enseignement::nombre($aPointer[$cours->id], 'élève à pointer', 'élèves à pointer').'.' }}</p>
                @endisset
                <p><x-ui.bouton href="{{ route('enseignement.cours', $cours) }}" :second="($aPointer[$cours->id] ?? 0) === 0">{{ ($aPointer[$cours->id] ?? 0) > 0 ? 'Faire l’appel' : 'Ouvrir ce cours' }}</x-ui.bouton></p>
            @else
                <p><strong>{{ $cours->etat() }}</strong></p>
                <x-dates-mandat :debut="$cours->starts_at" :fin="$cours->ends_at"/>
            @endif
            @if (! $cours->revoked_at && $cours->ends_at->isFuture())
                <details>
                    <summary>{{ $cours->accepted_at ? 'Ne plus donner ce cours' : 'Refuser ce cours' }}</summary>
                    <form method="post" action="{{ route('enseignement.repondre',$cours) }}">
                        @csrf
                        <input type="hidden" name="revision" value="{{ $cours->revision }}">
                        <x-ui.confirmation name="confirmation" value="on">Je renonce à ce cours. Mes autres accès seront conservés.</x-ui.confirmation>
                        <button class="secondaire" name="geste" value="retirer">Confirmer mon choix</button>
                    </form>
                </details>
            @endif
        </article>
    @endforeach
    @if ($affectations->isEmpty())<x-ui.vide>Aucun cours confié à ce compte.</x-ui.vide>@endif
    {{ $affectations->links() }}
    <x-essai-scolaire/>
</x-mise-en-page>
