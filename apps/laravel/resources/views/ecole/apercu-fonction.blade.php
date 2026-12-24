@use('App\Support\AdressesEcole')
<x-mise-en-page :mandat="$direction" titre="Vérifier les changements">
    <x-contexte :mandat="$direction"/>
    <h2>{{ $nom }} · {{ $site?->displayName() ?? 'Tous les sites' }}</h2>
    @if ($fonction->exists && $fonction->name !== $nom)
        <p>Nom précédent · {{ $fonction->name }}</p>
    @endif
    @foreach ($fonction::disponibles() as $cle=>$texte)
        <p><strong>{{ in_array($cle,$droits,true) ? (in_array($cle,$actuels,true) ? 'Conservé' : 'Ajouté') : (in_array($cle,$actuels,true) ? 'Retiré' : 'Non accordé') }}</strong> · {{ $texte }}</p>
    @endforeach
    @if ($enPause)
        <p>Des droits liés à des essais aujourd’hui en pause restent sur cette fonction. Ils ne sont pas détaillés ici.</p>
    @endif
    <h2>Personnes concernées</h2>
    @forelse ($personnes as $attribution)
        <p>{{ $attribution->user->name }} · {{ $attribution->campus->displayName($personnes->pluck('campus')) }} @if($attribution->status->value === 'suspendu') (suspendu) @endif</p>
    @empty
        <x-ui.vide>Personne n’a encore cette fonction.</x-ui.vide>
    @endforelse
    @if ($attentes->count())
        <x-ui.message>{{ \App\Support\Enseignement::nombre($attentes->count(), 'invitation en attente sera annulée', 'invitations en attente seront annulées') }}. Il faudra proposer les nouvelles conditions.</x-ui.message>
    @endif
    <form method="post" action="{{ AdressesEcole::fonctionsAdapter($direction) }}">
        @csrf
        <input type="hidden" name="fonction" value="{{ $fonction->id }}">
        <input type="hidden" name="site" value="{{ $site?->id }}">
        <input type="hidden" name="modele" value="{{ $fonction->template }}">
        <input type="hidden" name="revision" value="{{ $fonction->exists ? $fonction->revision : 0 }}">
        <input type="hidden" name="nom" value="{{ $nom }}">
        @foreach (array_diff($droits, $enPause) as $cle)<input type="hidden" name="droits[]" value="{{ $cle }}">@endforeach
        <input type="hidden" name="preuve" value="{{ $preuve }}">
        <button name="geste" value="confirmer">Confirmer cette version</button>
    </form>
    <p><a href="{{ AdressesEcole::fonctions($direction, ['fonction' => $fonction->id, 'modele' => $fonction->template]) }}">Annuler et revenir aux fonctions</a></p>
</x-mise-en-page>
