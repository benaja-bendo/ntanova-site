@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Models\CampusSectionProposal')
@use('App\Models\ProgramProposal')
@use('App\Support\AdressesEcole')
@use('App\Support\Enseignement')
@php
    $apercuUrl = AdressesEcole::apercuFamille($site, $mandat);
    $urgentUrl = AdressesEcole::retraitUrgent($site, $mandat);
@endphp
<x-mise-en-page :mandat="$mandat" :titre="'Ma page · '.$site->displayName()" :ecole="$site->institution">
    @if ($mandat)
        <x-contexte :mandat="$mandat"/>
    @else
        <p><a class="lien-compte" href="{{ route('admin.catalogue.index') }}">Catalogue</a> · <a href="{{ route('admin.rubriques.index') }}">Toutes les rubriques (administration)</a></p>
        <p class="contexte">
            <strong>Mode préparation assistée NTanova</strong> (préparer ou aider sur cette page, sous identité NTanova, sans mandat école)
            · {{ $site->institution->name }} · {{ $site->displayName() }}
            @if ($site->public_number) · nº {{ $site->public_number }} @else · Brouillon (non publié) @endif
        </p>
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

    <p class="indication">Chaque modification envoyée ici passe en vérification chez NTanova avant de paraître sur la page publique.</p>

    <div class="ma-page-barre">
        @if ($estPubliee)
            <a class="action" href="{{ $apercuUrl }}">Aperçu famille</a>
            <a class="action-secondaire" href="{{ $site->adressePublique() }}/">Voir la page publique</a>
        @else
            <a class="action" href="{{ route('admin.catalogue.publier.voir', $site) }}">Préparer la première publication</a>
        @endif
        @if ($mandat && $site->public_number)
            <a class="action-secondaire" href="{{ AdressesEcole::historique($site, $mandat) }}">Historique des modifications</a>
        @elseif (! $mandat)
            <a class="action-secondaire" href="{{ route('admin.historique', ['site' => $site->id]) }}">Historique des modifications</a>
        @endif
        @if ($peutConfirmer)
            <a class="action-secondaire" href="{{ AdressesEcole::confirmer($site, $mandat) }}">Confirmer la page</a>
        @endif
    </div>

    <x-affiche-ecole :etat="$affiche" :site="$site"/>

    @if (! empty($suivisUnifies))
        <section class="dossier" aria-label="En cours de vérification">
            <h2 class="mt-0">En cours de vérification ({{ count($suivisUnifies) }})</h2>
            <ul>
                @foreach ($suivisUnifies as $suivi)
                    <li>
                        @if ($suivi['urgent'])<span class="pastille-etat pastille-urgent">Prioritaire · Urgent</span>@endif
                        <strong>{{ $suivi['titre'] }}</strong>
                        · {{ $suivi['resume'] }}
                        — <span class="pastille-etat {{ $suivi['pastille'] }}">{{ $suivi['etat'] }}</span>
                        · <a href="{{ $suivi['url'] }}">Ouvrir le suivi</a>
                        @if ($suivi['apercu_url'])
                            · <a href="{{ $suivi['apercu_url'] }}">Prévisualiser cette modification</a>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @foreach ($groupes as $titreGroupe => $cartes)
        <section aria-labelledby="groupe-{{ Str::slug($titreGroupe) }}">
            <h2 id="groupe-{{ Str::slug($titreGroupe) }}">{{ $titreGroupe }}</h2>
            <div class="ma-page-grille">
                @foreach ($cartes as $carte)
                    <a class="carte-rubrique" href="{{ $carte['url'] }}">
                        <div class="carte-rubrique-haut">
                            <strong>{{ $carte['titre'] }}</strong>
                            <span class="pastille-etat {{ $carte['statut']['classe'] }}">{{ $carte['statut']['libelle'] }}</span>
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
                    <p><strong>Numéro public actuel :</strong> +{{ $telephoneRetirable }}</p>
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
