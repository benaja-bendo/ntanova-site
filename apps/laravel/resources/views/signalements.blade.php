<x-mise-en-page titre="Signaler une école absente">
    <p><a href="{{ route('annuaire') }}">Vérifier dans l’annuaire</a> avant l’envoi. Une déclaration ne donne aucun droit de gestion.</p>
    @if ($signalements->count())
        <h2>Mes signalements</h2>
        @foreach ($signalements as $item)
            <article class="dossier">
                <h3>{{ $item->school_name }} · {{ $item->city }}</h3>
                <p>{{ $item::ETATS[$item->status] }}</p>
                @if ($item->status === 'rattache' && $item->origin === 'direction')
                    <p><a class="lien-compte" href="{{ route('representation.index',['signalement'=>$item->id]) }}">Demander la gestion du site</a></p>
                @endif
                @foreach ($item->dialogue as $entree)
                    <p><strong>{{ $entree['action']==='repondre' ? 'Vous' : 'NTanova' }}</strong> · {{ $entree['texte'] }}</p>
                @endforeach
                @if (in_array($item->status,['soumis','precision','examen'], true))
                    <form method="post" action="{{ route('signalements.reagir',$item) }}">
                        @csrf
                        <input type="hidden" name="revision" value="{{ $item->revision }}">
                        @if ($item->status === 'precision')
                            <label>Précision <textarea name="message" maxlength="500"></textarea></label>
                            <button name="geste" value="repondre">Répondre</button>
                        @endif
                        <button name="geste" value="retirer">Retirer ma demande</button>
                    </form>
                @endif
            </article>
        @endforeach
        {{ $signalements->links() }}
    @endif
    <h2>Nouveau signalement</h2>
    <x-signaler :envoi="$envoi"/>
</x-mise-en-page>
