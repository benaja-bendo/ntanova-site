<x-mise-en-page titre="Mes affectations de professeur">
    <x-essai-scolaire/>
    @forelse ($affectations as $cours)
        <article class="dossier">
            <h2>{{ $cours->subject }}</h2>
            <p>{{ $cours->groupe->campus->institution->name }} · {{ $cours->groupe->campus->displayName() }}</p>
            <p>Proposée par la direction</p>
            @include('enseignement.detail')
            @if (!$cours->revoked_at && $cours->ends_at->isFuture())
                @if ($cours->invitationDisponible())
                    <form method="post" action="{{ route('enseignement.repondre',$cours) }}">
                        @csrf
                        <input type="hidden" name="revision" value="{{ $cours->revision }}">
                        <button name="geste" value="accepter">Accepter ce cours</button>
                    </form>
                @elseif ($cours->accepted_at && !$cours->starts_at->isFuture() && $cours->groupe->campus()->ouvert()->exists())
                    <p><a href="{{ route('ecole.choisir',$cours->groupe->campus->institution) }}">Choisir ma fonction</a></p>
                @endif
                <details>
                    <summary>{{ $cours->accepted_at ? 'Rendre ce cours' : 'Refuser le cours' }}</summary>
                    <form method="post" action="{{ route('enseignement.repondre',$cours) }}">
                        @csrf
                        <input type="hidden" name="revision" value="{{ $cours->revision }}">
                        <x-ui.confirmation name="confirmation" value="on">Je renonce à ce cours. Mes autres accès seront conservés.</x-ui.confirmation>
                        <button class="secondaire" name="geste" value="retirer">Confirmer mon choix</button>
                    </form>
                </details>
            @endif
        </article>
    @empty
        <x-ui.vide>Aucun cours confié à ce compte.</x-ui.vide>
    @endforelse
    {{ $affectations->links() }}
</x-mise-en-page>
