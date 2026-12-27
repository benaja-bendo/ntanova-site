<x-mise-en-page :mandat="$mandat" titre="Affectations des professeurs">
    <x-contexte :mandat="$mandat"/>
    <p><a class="lien-compte" href="{{ route('scolarite.gestion', [$mandat,$site]) }}">Dossiers et inscriptions</a></p>
    <h2>{{ $site->displayName() }}</h2>
    <x-essai-scolaire/>
    @if ($groupes->isEmpty())
        <p>Préparez une inscription pour créer le premier groupe de ce site.</p>
    @else
        <details>
            <summary>Confier un cours</summary>
            <form method="post" action="{{ route('enseignement.inviter',[$mandat,$site]) }}">
                @csrf
                <label>Adresse confirmée du professeur <input type="email" name="email" required value="{{ old('email') }}"></label>
                <label>Groupe
                    <select name="groupe" required>
                        <option value="">Choisir</option>
                        @foreach ($groupes as $groupe)
                            <option value="{{ $groupe->id }}" @selected(old('groupe')===$groupe->id)>{{ $groupe->libelle() }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Matière <input name="matiere" maxlength="80" required value="{{ old('matiere') }}"></label>
                <label>Répondre avant le <input name="repondre_avant" type="date" required value="{{ old('repondre_avant') }}"></label>
                <label>Premier jour de cours <input name="debut" type="date" required value="{{ old('debut') }}"></label>
                <label>Premier jour sans accès <input name="fin" type="date" required value="{{ old('fin') }}"></label>
                <fieldset><legend>Actions autorisées pour cette matière</legend>
                    @foreach (\App\Models\TeachingAssignment::DROITS as $cle=>$titre)
                        <label><input type="checkbox" name="droits[]" value="{{ $cle }}" @checked(in_array($cle,(array)old('droits',[]),true))> {{ $titre }}</label>
                    @endforeach
                </fieldset>
                <x-ui.confirmation name="confirmation">J’ai vérifié le compte, le groupe, la période et les actions confiées.</x-ui.confirmation>
                <button>Inviter le professeur</button>
            </form>
        </details>
    @endif
    <h2>Cours du site</h2>
    @forelse ($affectations as $cours)
        <article class="dossier">
            <h3>{{ $cours->subject }}</h3>
            <p>{{ $cours->user->name }} · {{ $cours->user->email }}</p>
            <p>{{ $cours->groupe->libelle() }}</p>
            <p><strong>{{ $cours->etat() }}</strong></p>
            @if (! $cours->accepted_at && ! $cours->revoked_at)
                <p>Réponse avant le {{ $cours->invitation_expires_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}.</p>
            @endif
            @include('enseignement.detail', ['quoi' => 'Ce que cette personne peut y faire'])
            @if (!$cours->revoked_at && $cours->ends_at->isFuture())
                <form method="post" action="{{ route('enseignement.retirer',[$mandat,$site,$cours]) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $cours->revision }}">
                    <x-ui.confirmation name="confirmation" value="on">Je confirme le retrait de cette affectation uniquement.</x-ui.confirmation>
                    <button class="secondaire">Retirer cette affectation</button>
                </form>
            @endif
        </article>
    @empty
        <x-ui.vide>Aucune affectation.</x-ui.vide>
    @endforelse
    {{ $affectations->links() }}
</x-mise-en-page>
