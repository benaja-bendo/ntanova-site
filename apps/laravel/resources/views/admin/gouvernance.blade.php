@use('App\Support\Demandes\Place')
<x-mise-en-page :titre="$ecole->name">
    <a href="{{ route('admin.gouvernance.index') }}">Directions et promoteurs</a>
    @foreach ($dossiers as $cas)
        <article @class(['dossier', 'dossier-vise' => $cas->id === $visee])>
            <h2>Désaccord · {{ $cas->campus_id ? $sites->firstWhere('id',$cas->campus_id)?->displayName($sites) : 'Tout l’établissement' }}</h2>
            <p>{{ $cas->reason }}</p>
            <form method="post" action="{{ Place::garder(route('admin.gouvernance.clore',[$ecole,$cas])) }}">
                @csrf
                <label>Conclusion de l’examen <textarea name="motif" required minlength="3" maxlength="500"></textarea></label>
                <button>Clore sans nommer</button>
            </form>
        </article>
    @endforeach
    @if ($ecole->kind !== 'publique')
        <h2>Promoteurs</h2>
        @foreach ($titres as $t)
            <article class="dossier">
                <h3>{{ $t->user->name }} · {{ $t->campus_id ? $sites->firstWhere('id',$t->campus_id)?->displayName($sites) : 'Tout l’établissement' }}</h3>
                <p>{{ $t->accepted_at ? 'Titre en exercice' : 'En attente de confirmation' }}</p>
                <details>
                    <summary>Examiner ou terminer le titre</summary>
                    <p>Vérification du {{ $t->verified_on->format('d/m/Y') }} · {{ $t->evidence }}</p>
                    <form method="post" action="{{ Place::garder(route('admin.gouvernance.terminer',[$ecole,$t])) }}">
                        @csrf
                        <label>Motif <textarea name="motif" required minlength="3" maxlength="500"></textarea></label>
                        <button class="secondaire">Mettre fin au titre et annuler ses nominations à venir</button>
                    </form>
                </details>
            </article>
        @endforeach
        <details>
            <summary>Vérifier un promoteur</summary>
            <form method="post" action="{{ Place::garder(route('admin.gouvernance.verifier',$ecole)) }}">
                @csrf
                <label>Adresse du compte confirmé <input name="email" type="email" required maxlength="254"></label>
                <label>Portée du titre
                    <select name="site">
                        <option value="">Tout l’établissement</option>
                        @foreach ($sites as $site)
                            <option value="{{ $site->id }}">{{ $site->nomEtVille($sites) }}</option>
                        @endforeach
                    </select>
                </label>
                <x-verification-direction/>
                <p>Le changement d’autorité annule les nominations à venir sur ce périmètre.</p>
                <button>Enregistrer la vérification</button>
            </form>
        </details>
    @endif
    <h2>Direction</h2>
    <x-directions :ecole="$ecole" :portees="$portees"/>
    <h2>Espaces privés</h2>
    <p>Ces décisions n’agissent pas sur l’annuaire.</p>
    @foreach ($sites as $site)
        <details>
            <summary>{{ $site->displayName($sites) }} · {{ ['ouvert'=>'Ouvert','suspendu'=>'Suspendu','a_verifier'=>'À vérifier'][$site->private_status] }}</summary>
            <form method="post" action="{{ Place::garder(route('admin.gouvernance.espace',[$ecole,$site])) }}">
                @csrf
                <input type="hidden" name="initial" value="{{ $site->private_status }}">
                <label>Motif de la décision <textarea name="motif" required minlength="3" maxlength="500"></textarea></label>
                @if ($site->private_status !== 'ouvert')<button name="statut" value="ouvert">Ouvrir l’espace privé</button>@endif
                @if ($site->private_status !== 'suspendu')<button class="secondaire" name="statut" value="suspendu">Suspendre l’espace privé</button>@endif
            </form>
        </details>
    @endforeach
</x-mise-en-page>
