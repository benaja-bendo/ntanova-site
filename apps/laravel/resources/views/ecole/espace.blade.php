@use('App\Support\AdressesEcole')
@use('App\Support\Enseignement')
<x-mise-en-page :mandat="$mandat" :titre="$mandat->institution->name" :ecole="$mandat->institution">
    <x-contexte :mandat="$mandat" :nom="false"/>

    @if ($aConfirmer->isNotEmpty() || $accordsAConfirmer->isNotEmpty())
        <section aria-labelledby="titre-a-confirmer">
            <h2 id="titre-a-confirmer">À confirmer</h2>
            @if ($aConfirmer->isNotEmpty())
                <p>NTanova a préparé une correction pour votre page. Rien ne change sans votre accord.</p>
            @endif
            @foreach ($sites->whereIn('id', $aConfirmer->keys()) as $site)
                <a class="choix" href="{{ AdressesEcole::maPage($site, $mandat) }}#a-confirmer">
                    <strong>{{ $aConfirmer[$site->id] === 1 ? 'Lire la correction et répondre' : 'Lire les '.$aConfirmer[$site->id].' corrections et répondre' }}</strong>
                    @if ($sites->count() > 1)<span>{{ $site->displayName($sites) }}</span>@endif
                </a>
            @endforeach
            @if ($accordsAConfirmer->isNotEmpty())
                <p>NTanova a noté un accord donné avant l’ouverture de votre compte. Relisez-le, puis confirmez-le ou retirez-le.</p>
            @endif
            @foreach ($accordsAConfirmer as $accord)
                @php($lieu = $sites->firstWhere('id', $accord->campus_id))
                @if ($lieu)
                    <a class="choix" href="{{ AdressesEcole::accords($lieu, $accord->section, $mandat) }}#a-confirmer">
                        <strong>{{ $accord->section->titre() }} : lire et répondre</strong>
                        @if ($sites->count() > 1)<span>{{ $lieu->displayName($sites) }}</span>@endif
                    </a>
                @endif
            @endforeach
        </section>
    @endif

    @if ($sites->isNotEmpty())
        <h2>Ma page</h2>
        <p class="indication">Toutes les informations affichées aux familles se mettent à jour ici, site par site.</p>
        @foreach ($sites as $site)
            <article class="carte-ecole-hub">
                <h3>{{ $site->displayName() }} @if ($site->public_number)<span class="pastille-etat pastille-publie">nº {{ $site->public_number }}</span>@endif</h3>
                @if ($site->label && ($site->city || $site->district))
                    <p class="indication mt-0">{{ implode(' · ', array_filter([$site->city, $site->district, $site->neighbourhood])) }}</p>
                @endif
                @if (($precisionsParSite[$site->id] ?? 0) > 0 || ($suivisParSite[$site->id] ?? 0) > 0)
                    <p class="indication">
                        @if (($precisionsParSite[$site->id] ?? 0) > 0)
                            <strong>{{ Enseignement::nombre($precisionsParSite[$site->id], 'précision attendue', 'précisions attendues') }} de votre école</strong> ·
                        @endif
                        {{ Enseignement::nombre($suivisParSite[$site->id] ?? 0, 'modification ou accord', 'modifications ou accords') }} en cours de suivi
                    </p>
                @endif
                @if ($site->public_number && $site->publication === \App\Enums\Publication::Publiee && $sitesFormations->contains($site->id))
                    <div class="ma-page-barre">
                        <a class="action" href="{{ AdressesEcole::maPage($site, $mandat) }}" aria-label="Gérer ma page · {{ $site->displayName($sites) }}">Gérer ma page</a>
                        <a class="action-secondaire" href="{{ AdressesEcole::apercuFamille($site, $mandat) }}" aria-label="Aperçu famille · {{ $site->displayName($sites) }}">Aperçu famille</a>
                        @if ($mandat->role === \App\Enums\RoleEcole::Directeur)
                            <a class="action-secondaire" href="{{ AdressesEcole::confirmer($site, $mandat) }}">Confirmer la page</a>
                        @endif
                    </div>
                    <p class="indication">
                        Accès directs :
                        <a href="{{ AdressesEcole::formations($site, $mandat) }}">Formations</a> ·
                        <a href="{{ AdressesEcole::rubrique($site, 'photos', $mandat) }}">Photos</a> ·
                        <a href="{{ AdressesEcole::rubrique($site, 'admissions', $mandat) }}">Admissions</a>
                    </p>
                @else
                    <a class="choix" href="{{ route('horaires.fiche', [$mandat, $site]) }}">
                        <strong>{{ $site->displayName($sites) }}</strong>
                        <span>Horaires et suivi des demandes</span>
                    </a>
                @endif
                <x-affiche-ecole :etat="$affiches[$site->id] ?? null" :site="$site"/>
            </article>
        @endforeach
    @else
        <p>Aucune page à gérer avec cette fonction.</p>
    @endif

    @if (($peutQuestions ?? false) || $mandat->role === \App\Enums\RoleEcole::Directeur)
        <h2>Échanges et équipe</h2>
        @if ($peutQuestions ?? false)
            <a class="choix" href="{{ AdressesEcole::questions($mandat) }}">
                <strong>Questions reçues</strong>
                <span>{{ $questions ? $questions.' à traiter' : 'Aucune question en attente' }}@if (($questionsNonLues ?? 0) > 0) · {{ $questionsNonLues }} non {{ $questionsNonLues === 1 ? 'lue' : 'lues' }}@endif</span>
            </a>
        @endif
        @if ($mandat->role === \App\Enums\RoleEcole::Directeur)
            <a class="choix" href="{{ AdressesEcole::equipe($mandat) }}"><strong>Mon équipe</strong><span>Membres actifs et accès</span></a>
            <a class="choix" href="{{ AdressesEcole::fonctions($mandat) }}"><strong>Adapter les fonctions</strong><span>Permissions par rôle dans votre établissement</span></a>
            <a class="choix" href="{{ AdressesEcole::invitations($mandat) }}"><strong>Inviter un gestionnaire de page</strong><span>Délégation nominative datée</span></a>
            <p><a href="{{ AdressesEcole::difficultes($mandat) }}">Difficultés transmises à la direction @if (($difficultesDirection ?? 0) > 0)({{ $difficultesDirection }})@endif</a></p>
        @endif
    @endif

    @if ($sitesScolaires->isNotEmpty() || $sitesArchives->isNotEmpty())
        <h2>Outils privés</h2>
        @foreach ($sitesScolaires as $site)
            <a class="choix" href="{{ route('scolarite.gestion', [$mandat, $site]) }}"><strong>Dossiers et inscriptions</strong><span>{{ $sites->count() > 1 ? $site->displayName($sites).' · ' : '' }}Essai fictif</span></a>
        @endforeach
        @foreach ($sitesArchives as $site)
            <a class="choix" href="{{ route('archives.gestion', [$mandat, $site]) }}"><strong>Accès aux archives</strong><span>{{ $sites->count() > 1 ? $site->displayName($sites).' · ' : '' }}Essai fictif</span></a>
        @endforeach
    @endif

    @foreach ($accords as $bloc)
        @if ($bloc['sites']->isNotEmpty())
            <h2>{{ $bloc['rubrique']->titre() }}</h2>
            @foreach ($bloc['sites'] as $site)
                <a class="choix" href="{{ AdressesEcole::accords($site, $bloc['rubrique'], $mandat) }}">{{ $sites->count() > 1 ? $site->displayName($sites).' · ' : '' }}{{ $bloc['rubrique']->titre() }}</a>
            @endforeach
        @endif
    @endforeach
</x-mise-en-page>
