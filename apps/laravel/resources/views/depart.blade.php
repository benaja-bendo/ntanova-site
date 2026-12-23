@use('App\Support\Enseignement')
<x-mise-en-page :titre="$seul ? 'Rendre une fonction' : 'Quitter l’établissement'">
    <h2>{{ $ecole->name }}</h2>
    <p>Ces accès prendront fin dès votre confirmation, y compris les fonctions suspendues ou à venir.</p>
    <ul>
        @foreach ($mandats as $m)
            <li>{{ $m->libelle() }} · {{ $m->campus?->nomEtVille($mandats->pluck('campus')) ?? 'Tout l’établissement' }} · {{ $m->etatLisible() }}</li>
        @endforeach
    </ul>
    @if ($liens->count() || $accesEnPause)
        <h2>Accès scolaires qui vont prendre fin</h2>
        @if ($liens->count())
            <ul>
                @foreach ($liens as $lien)
                    <li>
                        @if ($lien instanceof \App\Models\ArchiveGrant)
                            Archive · {{ $lien->document->title }} · {{ $lien->inscription->school_year }}
                        @elseif ($lien instanceof \App\Models\TeachingAssignment)
                            Professeur · {{ $lien->subject }} · {{ $lien->groupe->campus?->displayName() }} · {{ $lien->groupe->libelle() }}
                        @else
                            {{ $lien->kind==='etudiant'?'Étudiant':'Représentant' }} · {{ $lien->campus?->displayName() }} · {{ $lien->school_year }} · {{ $lien->reference }}
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
        @if ($accesEnPause)
            <p>Des accès scolaires, liés à des essais aujourd’hui en pause, prendront aussi fin. Ils ne sont pas détaillés ici.</p>
        @endif
        <p>Le départ ne radie personne et ne supprime aucun document.</p>
    @endif
    @if ($directeur)
        <p class="attention">Vous quittez la direction. Le poste pourra rester vacant. Prévenez le promoteur ou NTanova pour préparer la passation. Les délégations acceptées continueront jusqu’à leur échéance ou leur retrait.</p>
    @endif
    @if ($titres->count())
        <p class="attention">Vos accès de promoteur seront fermés. NTanova devra examiner la représentation. Ce geste ne constitue pas une cession de propriété.</p>
    @endif
    <p>Seront annulées : {{ Enseignement::nombre($envoyees->count(), 'invitation envoyée', 'invitations envoyées') }} et {{ Enseignement::nombre($invitations->count(), 'invitation reçue', 'invitations reçues') }}. {{ Enseignement::nombre($demandes->count(), 'demande de représentation sera retirée', 'demandes de représentation seront retirées') }}.</p>
    <p>Votre compte personnel et les autres établissements restent inchangés. Les dossiers conservés par l’établissement subsistent.</p>
    <form method="post" action="{{ route('acces.quitter',$ecole) }}">
        @csrf
        <input type="hidden" name="mandat" value="{{ $seul }}">
        <input type="hidden" name="preuve" value="{{ $preuve }}">
        <label><input type="checkbox" name="confirmation" value="1" required> Je comprends qu’un retour demandera une nouvelle autorisation.</label>
        <button name="geste" value="retirer">{{ $seul ? 'Rendre cette fonction' : 'Quitter cet établissement' }}</button>
    </form>
    <p><a href="{{ route('acces.index') }}">Annuler</a></p>
</x-mise-en-page>
