@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Models\CampusSectionProposal')
@use('App\Models\ProgramProposal')
@use('App\Support\AdressesEcole')
@use('App\Support\Demandes\Place')
@use('App\Support\Enseignement')
@use('App\Support\TelephoneCongo')
@php
    $apercuUrl = AdressesEcole::apercuFamille($site, $mandat);
    $urgentUrl = AdressesEcole::retraitUrgent($site, $mandat);
@endphp
<x-mise-en-page :mandat="$mandat" :titre="$mandat ? 'Ma page · '.$site->displayName() : 'Corriger la page · '.$site->institution->name" :ecole="$site->institution">
    @if ($mandat)
        <x-contexte :mandat="$mandat"/>
    @else
        <p class="contexte">{{ $site->displayName() }}@if ($site->public_number) · nº {{ $site->public_number }}@else · Page pas encore en ligne @endif</p>
        @if (! Place::portee(request()) && auth()->user()->peutEnInterne('decider'))
            <p><a class="lien-compte" href="{{ route('admin.catalogue.site', $site) }}">Dossier de l’école</a></p>
        @endif
    @endif

    @if ($masques)
        <div class="attention" role="status">
            @foreach ($masques as $phrase)
                <p>{{ $phrase }}</p>
            @endforeach
            <p>NTanova traite {{ $mandat ? 'votre' : 'la' }} demande de retrait urgent en priorité.</p>
            @if ($estPubliee)
                <p><a href="{{ $site->adressePublique() }}/">Vérifier sur la page publique</a></p>
            @endif
        </div>
    @endif

    @if ($aConfirmer->isNotEmpty() || $accordsAConfirmer->isNotEmpty())
        <section id="a-confirmer" aria-labelledby="titre-a-confirmer">
            <h2 id="titre-a-confirmer">À confirmer ({{ $aConfirmer->count() + $accordsAConfirmer->count() }})</h2>
            @foreach ($aConfirmer as $item)
                @include($item instanceof ProgramProposal ? 'formations.suivi' : 'rubriques.suivi', ['relecture' => false, 'decision' => false, 'publication' => false])
            @endforeach
            @foreach ($accordsAConfirmer as $item)
                <x-accord-a-confirmer :item="$item" :site="$site" :mandat="$mandat"/>
            @endforeach
        </section>
    @endif

    @if ($mandat)
        <p class="indication">Chaque modification envoyée ici est relue par NTanova avant de paraître sur la page publique.</p>
    @elseif ($ecoleConfirme)
        <p>L’école confirme chaque correction avant qu’elle paraisse.</p>
    @elseif ($blocageRepresentation)
        <x-ui.message>{{ $blocageRepresentation }}</x-ui.message>
    @else
        <p>Choisis ce que tu veux corriger. Rien ne paraît sans une décision de NTanova.</p>
    @endif

    <div class="ma-page-barre">
        @if ($estPubliee)
            <x-ui.bouton href="{{ $apercuUrl }}">Aperçu famille</x-ui.bouton>
            <x-ui.bouton href="{{ $site->adressePublique() }}/" second>Voir la page publique</x-ui.bouton>
        @else
            <x-ui.bouton href="{{ Place::garder(route('admin.catalogue.publier.voir', $site)) }}">Préparer {{ $site->miseEnLigne() }}</x-ui.bouton>
        @endif
        @if ($mandat && $site->public_number)
            <x-ui.bouton href="{{ AdressesEcole::historique($site, $mandat) }}" second>Historique des modifications</x-ui.bouton>
        @elseif (! $mandat)
            <x-ui.bouton href="{{ Place::garder(route('admin.historique', ['site' => $site->id])) }}" second>Historique des modifications</x-ui.bouton>
        @endif
        @if ($peutConfirmer)
            <x-ui.bouton href="{{ AdressesEcole::confirmer($site, $mandat) }}" second>Confirmer la page</x-ui.bouton>
        @endif
    </div>

    <x-affiche-ecole :etat="$affiche" :site="$site"/>

    @if (! empty($suivisUnifies))
        <x-ui.bloc aria-label="{{ $mandat ? 'Vos demandes' : 'Demandes en cours' }}">
            <h2 class="mt-0">{{ $mandat ? 'Vos demandes' : 'Demandes en cours' }} ({{ count($suivisUnifies) }})</h2>
            <ul>
                @foreach ($suivisUnifies as $suivi)
                    <li>
                        @if ($suivi['urgent'])<x-ui.etat ton="urgent">Prioritaire · Urgent</x-ui.etat>@endif
                        <strong>{{ $suivi['titre'] }}</strong>
                        · {{ $suivi['resume'] }}
                        — <x-ui.etat :ton="$suivi['pastille']">{{ $suivi['etat'] }}</x-ui.etat>
                        @if ($suivi['motif'] ?? null)<br>{{ $suivi['motif'] }}@endif
                        · <a href="{{ $suivi['url'] }}">Ouvrir le suivi</a>
                        @if ($suivi['apercu_url'])
                            · <a href="{{ $suivi['apercu_url'] }}">Prévisualiser cette modification</a>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-ui.bloc>
    @endif

    @foreach ($groupes as $titreGroupe => $cartes)
        <section aria-labelledby="groupe-{{ Str::slug($titreGroupe) }}">
            <h2 id="groupe-{{ Str::slug($titreGroupe) }}">{{ $titreGroupe }}</h2>
            <div class="ma-page-grille">
                @foreach ($cartes as $carte)
                    <a class="carte-rubrique" href="{{ $carte['url'] }}">
                        <div class="carte-rubrique-haut">
                            <strong>{{ $carte['titre'] }}</strong>
                            <x-ui.etat :ton="$carte['statut']['classe']">{{ $carte['statut']['libelle'] }}</x-ui.etat>
                        </div>
                        <p>{{ $carte['resume'] }}</p>
                        @isset($carte['refus'])
                            <p>Refus du {{ Enseignement::date($carte['refus']['le']) }} : {{ $carte['refus']['motif'] }}</p>
                        @endisset
                    </a>
                @endforeach
            </div>
        </section>
    @endforeach

    @if ($mediasRetirables->isNotEmpty() || filled($telephoneRetirable))
        <section class="bloc-urgent" aria-labelledby="titre-retrait-urgent">
            <h2 id="titre-retrait-urgent">Demander un retrait urgent</h2>
            <p class="indication">Passe en tête de file chez NTanova (ex. visage visible sur une photo, ancien numéro réattribué).</p>

            @if ($mediasRetirables->isNotEmpty())
                <form method="post" action="{{ $urgentUrl }}" aria-label="Retrait urgent d’une photo">
                    @csrf
                    <input type="hidden" name="rubrique" value="photos">
                    <label for="urgent-photo-cible">Photo concernée</label>
                    <select id="urgent-photo-cible" name="cible" required>
                        @foreach ($mediasRetirables as $media)
                            <option value="{{ $media->id }}">
                                {{ ContenuRubrique::GENRES_MEDIA[$media->kind] ?? ($media->kind === 'signboard' ? 'Enseigne' : $media->kind) }}
                                @if ($media->caption) — {{ $media->caption }}@endif
                            </option>
                        @endforeach
                    </select>
                    <label for="urgent-photo-motif">Pourquoi retirer cette photo en urgence ?</label>
                    <textarea id="urgent-photo-motif" name="motif" rows="2" minlength="3" maxlength="500" required></textarea>
                    <button type="submit" value="retirer">Envoyer le retrait urgent</button>
                </form>
            @endif

            @if (filled($telephoneRetirable))
                <form method="post" action="{{ $urgentUrl }}" aria-label="Retrait urgent du numéro public">
                    @csrf
                    <input type="hidden" name="rubrique" value="telephone">
                    <input type="hidden" name="cible" value="{{ $telephoneRetirable }}">
                    <p><strong>Numéro public actuel :</strong> {{ TelephoneCongo::lisible($telephoneRetirable) ?? $telephoneRetirable }}</p>
                    <label for="urgent-tel-motif">Pourquoi retirer ce numéro en urgence ?</label>
                    <textarea id="urgent-tel-motif" name="motif" rows="2" minlength="3" maxlength="500" required></textarea>
                    <button type="submit" value="retirer">Retirer le numéro en urgence</button>
                </form>
            @endif
        </section>
    @endif

    @if ($mandat)
        <p><a class="lien-compte" href="{{ AdressesEcole::espace($mandat, $site) }}">Retour à mon espace école</a></p>
    @endif
</x-mise-en-page>
