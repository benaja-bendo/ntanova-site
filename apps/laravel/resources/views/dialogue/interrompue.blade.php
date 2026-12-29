<x-mise-en-page titre="Votre question n’est pas partie" :retour="['adresse' => route('dialogue.index'), 'libelle' => 'Messages']">
    <p role="alert">
        @if ($motif ?? null)
            {{ $motif }}
        @elseif (! $site)
            La page de cette école n’est plus publiée. Rien n’a été envoyé.
        @elseif (! $joignable)
            Cette école ne reçoit plus de questions sur NTanova pour le moment. Rien n’a été envoyé.
        @else
            Les informations de la page ont changé pendant que vous écriviez. Rien n’a été envoyé. Relisez la page, puis posez à nouveau votre question.
        @endif
    </p>
    @if ($texte !== '')
        <label for="texte">Votre texte, à copier si vous voulez le garder</label>
        <textarea id="texte" rows="6" readonly aria-describedby="aide-texte">{{ $texte }}</textarea>
        <p id="aide-texte" class="indication">NTanova ne l’a pas enregistré. Il disparaît quand vous quittez cette page.</p>
    @endif
    @if ($site)
        <p><x-ui.bouton href="{{ $site->adressePublique() }}/">{{ $joignable ? 'Relire la page de l’école' : 'Voir la page de l’école' }}</x-ui.bouton></p>
    @endif
    <p><a class="lien-compte" href="{{ route('annuaire') }}/">Voir les écoles</a></p>
</x-mise-en-page>
