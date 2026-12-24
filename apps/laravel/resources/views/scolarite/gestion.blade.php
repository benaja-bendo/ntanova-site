<x-mise-en-page :mandat="$mandat" titre="Dossiers et inscriptions">
    <x-contexte :mandat="$mandat"/>
    <h2>{{ $site->displayName() }}</h2>
    <x-essai-scolaire/>
    @if ($affecter)
        <p><a href="{{ route('enseignement.equipe',[$mandat,$site]) }}">Affectations des professeurs</a></p>
    @endif
    @if ($preparer)
        <details>
            <summary>Préparer une inscription</summary>
            <form method="post" action="{{ route('scolarite.inscrire',[$mandat,$site]) }}">
                @csrf
                <label>Référence interne de l’école <input name="reference" maxlength="40" value="{{ old('reference') }}" required></label>
                <label>Alias fictif <input name="alias" maxlength="80" value="{{ old('alias') }}" required></label>
                <label><input type="checkbox" name="reinscription" value="1"> J’ai vérifié le dossier existant pour cette nouvelle inscription.</label>
                <label>Année scolaire <input name="annee" placeholder="2026-2027" maxlength="9" required value="{{ old('annee') }}"></label>
                <label>Formation <input name="formation" maxlength="100" required value="{{ old('formation') }}"></label>
                <label>Groupe <input name="groupe" maxlength="60" required value="{{ old('groupe') }}"></label>
                <label>Premier jour <input type="date" name="debut" required value="{{ old('debut') }}"></label>
                <label>Premier jour sans accès <input type="date" name="fin" required value="{{ old('fin') }}"></label>
                <label><input type="checkbox" name="fictif" value="1" required> L’inscription est fictive.</label>
                <button>Enregistrer l’inscription</button>
            </form>
        </details>
    @endif
    @if ($decider)
        <h2>Demandes et rattachements</h2>
        @forelse ($demandes as $item)
            <article class="dossier">
                <h3>{{ $item->user->name }} · {{ $item->kind==='etudiant'?'Étudiant':'Représentant' }}</h3>
                <p>{{ $item->user->email }} · {{ $item->school_year }} · {{ $item->reference }}</p>
                <p>{{ ($item->invitationEchue() ? 'Invitation échue' : \App\Models\AcademicLink::ETATS[$item->status]) }}</p>
                @if ($item->kind==='famille' && $item->autorisationFamiliale)
                    @include('famille.perimetre',['autorisation'=>$item->autorisationFamiliale])
                    @if ($item->autorisationFamiliale->aReexaminer())<p>Réexamen nécessaire avant toute consultation.</p>@endif
                @endif
                @foreach ($item->dialogue as $message)
                    <p><strong>{{ $message['auteur']==='Vous'?'Demandeur':'École' }}</strong> · {{ $message['texte'] }}</p>
                @endforeach
                @if (auth()->id()===$item->user_id)
                    <p>Une autre personne doit vérifier cette demande.</p>
                @else
                    @include('scolarite.decision')
                @endif
            </article>
        @empty
            <p>Aucune demande pour ce site.</p>
        @endforelse
        {{ $demandes->links() }}
    @endif
    <h2>Inscriptions du site</h2>
    @forelse ($liste as $inscription)
        <article class="dossier">
            <h3>{{ $inscription->dossier->alias }}</h3>
            <p>{{ $inscription->dossier->reference }} · {{ $inscription->groupe->libelle() }}</p>
            <p>{{ $inscription->terminee() ? 'Inscription terminée' : 'Fin de l’accès le '.$inscription->ends_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}</p>
            @if ($decider && !$inscription->terminee())
                <details>
                    <summary>Inviter l’étudiant</summary>
                    <form method="post" action="{{ route('scolarite.inviter',[$mandat,$site,$inscription]) }}">
                        @csrf
                        <label>Adresse confirmée de son compte <input type="email" name="email" required></label>
                        <label>Répondre avant le <input name="repondre_avant" type="date" required></label>
                        <x-controle-inscription/>
                        <button>Inviter dans Mon compte</button>
                    </form>
                </details>
                @if (\App\Support\ServicesScolaires::actif('famille'))
                    <details>
                        <summary>Inviter un représentant</summary>
                        <form method="post" action="{{ route('famille.inviter',[$mandat,$site,$inscription]) }}">
                            @csrf
                            <label>Adresse confirmée de son compte <input type="email" name="email" required></label>
                            <label>Répondre avant le <input name="repondre_avant" type="date" required></label>
                            @include('famille.verification')
                            <button>Inviter ce représentant</button>
                        </form>
                    </details>
                @endif
                <details>
                    <summary>Terminer cette inscription</summary>
                    <form method="post" action="{{ route('scolarite.clore',[$mandat,$site,$inscription]) }}">
                        @csrf
                        <label><input type="checkbox" name="confirmation" required> Je confirme la fin de cette inscription et des accès courants associés.</label>
                        <button>Clore l’inscription</button>
                    </form>
                </details>
            @endif
            @if ($documents)
                <details>
                    <summary>Documents de cette inscription</summary>
                    @foreach ($inscription->documents as $document)
                        <form method="post" action="{{ route('scolarite.retirerDocument',[$mandat,$site,$document]) }}">
                            @csrf
                            <p>{{ $document->title }}</p>
                            <button class="secondaire">Retirer ce document</button>
                        </form>
                    @endforeach
                    <form method="post" action="{{ route('scolarite.valider',[$mandat,$site,$inscription]) }}">
                        @csrf
                        <label>Titre <input name="titre" maxlength="100" required></label>
                        <label>Contenu fictif <textarea name="texte" maxlength="1200" required></textarea></label>
                        <label><input type="checkbox" name="fictif" value="1" required> Je valide ce spécimen pour cette inscription.</label>
                        <button>Valider le document</button>
                    </form>
                </details>
            @endif
        </article>
    @empty
        <p>Aucune inscription pour ce site.</p>
    @endforelse
    {{ $liste->links() }}
</x-mise-en-page>
