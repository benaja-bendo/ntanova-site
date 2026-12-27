@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Support\Demandes\Place')
@use('App\Support\Enseignement')
@php
    $repris = old('formulaire');
    // Un accès actif n'ouvre rien quand son lieu, ou tous les lieux pour un rôle général, ont leur espace privé fermé.
    $ferme = fn (?string $id): bool => $id ? $sites->firstWhere('id', $id)?->private_status !== 'ouvert' : $sites->every(fn ($un) => $un->private_status !== 'ouvert');
    $etat = fn ($acces) => $acces->etatLisible() === 'Actif' && $ferme($acces->campus_id) ? 'Accès gardé, n’entre pas pour le moment : espace privé fermé' : $acces->etatLisible();
    $lieu = fn (?string $id) => $id ? ($sites->firstWhere('id', $id)?->nomEtVille($sites) ?? 'Un lieu fermé') : 'Toute l’école';
@endphp
<x-mise-en-page :titre="$ecole->name">
    @unless (Place::portee(request()))<p class="retour-a-traiter"><a href="{{ route('admin.gouvernance.index') }}"><x-public.icone nom="retour"/>Directions et promoteurs</a></p>@endunless
    <p class="indication">{{ $sites->map(fn ($un) => $un->nomEtVille($sites))->take(4)->implode(' · ') }}{{ $sites->count() > 4 ? ' et '.($sites->count() - 4).' de plus' : '' }}</p>
    @foreach ($dossiers as $cas)
        @php($ici = $repris === 'clore-'.$cas->id)
        <article id="desaccord-{{ $cas->id }}" @class(['dossier', 'dossier-vise' => $cas->id === $visee])>
            <h2>Désaccord · {{ $lieu($cas->campus_id) }}</h2>
            <p>{{ $cas->reason }}</p>
            <p class="indication">Ouvert le {{ Enseignement::date($cas->created_at->copy()->timezone('Africa/Brazzaville')) }}. Tant qu’il l’est, personne ne peut être nommé à la direction ici, et rien de nouveau ne paraît pour cette école.</p>
            <p>{{ $dossiers->count() > 1 ? DesaccordOuvert::RESTE_EN_ATTENTE : DesaccordOuvert::A_LA_CLOTURE }}</p>
            <form method="post" action="{{ Place::garder(route('admin.gouvernance.clore', [$ecole, $cas])) }}" @if ($ici) id="saisie" data-non-envoye @endif>
                @csrf
                <input type="hidden" name="formulaire" value="clore-{{ $cas->id }}">
                <x-ui.champ nom="motif" :id="'conclusion-'.$cas->id" libelle="Ce que tu as vérifié, et ta conclusion" aide="Reste dans l’administration." :lignes="3" minlength="3" maxlength="500" required :fautif="$ici">{{ $ici ? old('motif') : '' }}</x-ui.champ>
                <x-ui.bouton>Relire avant de clore</x-ui.bouton>
            </form>
        </article>
    @endforeach

    <h2>Direction</h2>
    <x-directions :ecole="$ecole" :portees="$portees"/>

    @if ($ecole->kind !== 'publique')
        <h2>Promoteurs</h2>
        <p class="indication">La personne à qui l’école appartient. Elle choisit la direction, sans entrer dans la page ni dans les dossiers.</p>
        @if ($titres->isEmpty())<p>Aucun promoteur vérifié.</p>@endif
        @foreach ($titres as $t)
            @php($ici = $repris === 'terminer-'.$t->id)
            <article class="dossier">
                <h3>{{ $t->user->name }} · {{ $lieu($t->campus_id) }}</h3>
                <p>{{ $t->accepted_at ? 'Promoteur vérifié.' : 'Doit encore confirmer depuis « Mon compte ».' }} <a href="{{ route('admin.utilisateurs.voir', $t->user_id) }}">Voir ses accès</a></p>
                <p class="indication">Vérifié le {{ Enseignement::date($t->verified_on) }} · {{ ['appel' => 'par un appel', 'sur_place' => 'sur place', 'ecrit' => 'par un écrit'][$t->verification_channel] ?? 'par NTanova' }}</p>
                @if ($t->user_id === auth()->id())
                    <p class="indication">C’est toi : un autre membre de l’équipe doit le changer.</p>
                @else
                    <details class="detail-fiche" @if ($ici) open @endif>
                        <summary>Retirer ce promoteur</summary>
                        <form method="post" action="{{ Place::garder(route('admin.gouvernance.terminer', [$ecole, $t])) }}" @if ($ici) id="saisie" data-non-envoye @endif>
                            @csrf
                            <input type="hidden" name="formulaire" value="terminer-{{ $t->id }}">
                            <x-ui.champ nom="motif" :id="'fin-'.$t->id" libelle="Motif" aide="Reste dans l’administration." :lignes="2" minlength="3" maxlength="500" required :fautif="$ici">{{ $ici ? old('motif') : '' }}</x-ui.champ>
                            <x-ui.bouton second>Relire avant de retirer</x-ui.bouton>
                        </form>
                    </details>
                @endif
            </article>
        @endforeach
        @php($ici = $repris === 'verifier')
        <details class="detail-fiche" @if ($ici) open @endif>
            <summary>Ajouter un promoteur vérifié</summary>
            <form method="post" action="{{ Place::garder(route('admin.gouvernance.verifier', $ecole)) }}" @if ($ici) id="saisie" data-non-envoye @endif>
                @csrf
                <input type="hidden" name="formulaire" value="verifier">
                <x-ui.champ nom="email" id="email-promoteur" libelle="Adresse e-mail de la personne" aide="Son compte doit exister et son adresse être confirmée." type="email" maxlength="254" autocomplete="off" required :fautif="$ici" :value="$ici ? old('email') : ''"/>
                <label for="site-promoteur">L’école entière, ou un seul lieu ?</label>
                <select id="site-promoteur" name="site">
                    <option value="">Toute l’école</option>
                    @foreach ($sites as $site)<option value="{{ $site->id }}" @selected($ici && old('site') === $site->id)>{{ $site->nomEtVille($sites) }}</option>@endforeach
                </select>
                <x-verification-direction id="promoteur" :repris="$ici"/>
                <x-ui.bouton>Relire avant d’enregistrer</x-ui.bouton>
            </form>
        </details>
    @endif

    <h2 id="equipe">Qui a un accès</h2>
    @if ($acces->isEmpty())
        <p>Personne pour le moment.</p>
    @else
        <ul class="lignes-relais">
            @foreach ($acces as $un)
                <li><a href="{{ route('admin.utilisateurs.voir', $un->user_id) }}"><span><strong>{{ $un->user->name }}</strong><span class="indication">{{ $un->libelle() }} · {{ $lieu($un->campus_id) }} · {{ $etat($un) }}</span></span></a></li>
            @endforeach
        </ul>
        {{ $acces->fragment('equipe')->links() }}
    @endif

    <section class="decisions-rares" aria-labelledby="titre-prive">
        <h2 id="titre-prive">Espace privé</h2>
        <p class="indication">Là où l’équipe de l’école travaille. La page publique n’en dépend pas.</p>
        @foreach ($sites as $site)
            <article class="dossier">
                <h3>{{ $site->nomEtVille($sites) }}</h3>
                @if ($peutRanger)<p><a href="{{ route('admin.catalogue.site', [$site, 'sim_operation' => 'transferer_site']) }}#simulation-structurelle">Ce lieu est à une autre école ?</a></p>@endif
                <p>{{ ['ouvert' => 'Ouvert : l’équipe peut y entrer.', 'suspendu' => 'Suspendu : plus personne n’y entre.', 'a_verifier' => 'Pas encore ouvert : personne n’y entre.'][$site->private_status] }}</p>
                @foreach (['ouvert' => ['Ouvrir l’espace privé', 'Relire avant d’ouvrir'], 'suspendu' => ['Suspendre l’espace privé', 'Relire avant de suspendre']] as $statut => [$geste, $relire])
                    @continue($site->private_status === $statut)
                    @php($ici = $repris === 'espace-'.$site->id.'-'.$statut)
                    <details class="detail-fiche" @if ($ici) open @endif>
                        <summary>{{ $geste }}</summary>
                        <form method="post" action="{{ Place::garder(route('admin.gouvernance.espace', [$ecole, $site])) }}" @if ($ici) id="saisie" data-non-envoye @endif>
                            @csrf
                            <input type="hidden" name="formulaire" value="espace-{{ $site->id }}-{{ $statut }}">
                            <input type="hidden" name="initial" value="{{ $site->private_status }}">
                            <x-ui.champ nom="motif" :id="'espace-'.$statut.'-'.$site->id" libelle="Motif" aide="Reste dans l’administration." :lignes="2" minlength="3" maxlength="500" required :fautif="$ici">{{ $ici ? old('motif') : '' }}</x-ui.champ>
                            <x-ui.bouton name="statut" :value="$statut" :second="$statut === 'suspendu'">{{ $relire }}</x-ui.bouton>
                        </form>
                    </details>
                @endforeach
            </article>
        @endforeach
    </section>
</x-mise-en-page>
