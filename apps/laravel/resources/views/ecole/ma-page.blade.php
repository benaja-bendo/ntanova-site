@use('App\Actions\Pages\LignesDeMaPage')
@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Actions\Trafic\LireTrafic')
@use('App\Enums\RubriquePublique')
@use('App\Models\ProgramProposal')
@use('App\Support\AdressesEcole')
@use('App\Support\Demandes\Place')
@use('App\Support\Enseignement')
@use('App\Support\IdentiteEcole')
@use('App\Support\TelephoneCongo')
@php
    $ecole = $site->institution;
    $apercuUrl = AdressesEcole::apercuFamille($site, $mandat);
    $urgentUrl = AdressesEcole::retraitUrgent($site, $mandat);
    $retirable = $mediasRetirables->isNotEmpty() || filled($telephoneRetirable);
    $couverture = $presentation['couverture'] ?? null;
    $logo = $presentation['logo'] ?? null;
    $identiteVisuelle = new IdentiteEcole($ecole);
    $lieuResume = implode(' · ', array_filter([
        $site->label,
        implode(', ', array_unique(array_filter([$site->neighbourhood, $site->district, $site->city]))),
        $site->public_number ? "nº\u{A0}".$site->public_number : null,
    ]));
    $peutModales = $mandat !== null;
    $peutPhotos = $peutModales && ($estIntervention || ($optionsPage['photos'] ?? true));
    $peutIdentite = $peutModales && ($estIntervention || ($optionsPage['identite'] ?? true));
    $peutMot = $peutModales && $peutCommun && ($estIntervention || ($optionsPage['mot_direction'] ?? true));
    $peutTelRapide = $peutModales && ($peutRepondre['telephone'] ?? false) && filled($preuveTelephone) && ($estIntervention || ($optionsPage['telephone'] ?? true));
    $iconesRubriques = [
        'identite' => 'batiment',
        'localisation' => 'lieu',
        'photos' => 'photos',
        'enseignement' => 'livre',
        'formations' => 'ecole',
        'places_effectifs' => 'liste',
        'telephone' => 'telephone',
        'frais' => 'trafic',
        'admissions' => 'horloge',
        'equipements' => 'coche',
        'agrements' => 'acces',
        'mot_direction' => 'message',
        'actualites' => 'partager',
    ];
    $titresOnglets = [
        'Identité et lieu' => 'Présentation & lieu',
        'Offre et pédagogie' => 'Cours & formations',
        'Inscriptions et contacts' => 'Contacts & tarifs',
        'Confiance et vie de l’école' => 'Vie & confiance',
    ];
    $jour = ContenuRubrique::jour();
    $pourQui = implode(' · ', array_unique(array_filter([$ecole->name, $site->nomEtVille(), $site->public_number ? 'nº '.$site->public_number : null])));
@endphp
<x-mise-en-page :mandat="$mandat" :titre="$mandat ? 'Gestion de la page publique · '.$site->displayName() : 'Corriger la page · '.$ecole->name" :ecole="$ecole">
    <x-slot:entete>
        @if ($mandat && ($questionRetour = \App\Support\RetourQuestion::adresse(request(), $mandat, $site)))
            <p class="retour-a-traiter"><a href="{{ $questionRetour }}"><x-public.icone nom="retour"/>Revenir à la question</a></p>
        @endif
        <section class="pp-hero" aria-labelledby="pp-titre-page">
            {{-- Bannière de couverture façon page Facebook / LinkedIn --}}
            <div class="pp-couverture">
                @if ($couverture && $estPubliee)
                    <img src="{{ route('annuaire.media', [$site->public_number, $couverture->public_code, 'apercu']) }}"
                        alt="{{ $couverture->alt_text ?: 'Photo de couverture de '.$ecole->name }}">
                @else
                    <div class="pp-couverture-vide">
                        @if ($mandat && ! $peutPhotos)<span>Aucune photo de couverture.</span>@endif
                    </div>
                @endif

                @if ($peutPhotos)
                    <button type="button" class="pp-couverture-btn" data-ouvrir-dialog="dialog-couverture">
                        <x-public.icone nom="photos"/>
                        <span>{{ $couverture ? 'Changer la couverture' : 'Ajouter une couverture' }}</span>
                    </button>
                @elseif (! $mandat)
                    <a class="pp-couverture-btn" href="{{ Place::garder(AdressesEcole::rubrique($site, 'photos', null)) }}">
                        <x-public.icone nom="photos"/>
                        <span>{{ $couverture ? 'Gérer la couverture' : 'Ajouter une couverture' }}</span>
                    </a>
                @endif
            </div>

            <div class="pp-hero-corps">
                <div class="pp-hero-ligne">
                    {{-- Logo chevauchant la bannière --}}
                    <div class="pp-logo-bloc">
                        <div class="pp-logo-cadre">
                            @if ($logo && $estPubliee)
                                <img src="{{ route('annuaire.media', [$site->public_number, $logo->public_code, 'apercu']) }}"
                                    alt="Logo de {{ $ecole->name }}">
                            @else
                                <span class="pp-logo-initiales" aria-hidden="true"
                                    style="background-color:{{ $identiteVisuelle->couleur }};color:{{ $identiteVisuelle->encre }}">{{ $identiteVisuelle->initiales }}</span>
                            @endif
                        </div>
                        @if ($peutPhotos && $peutCommun)
                            <button type="button" class="pp-logo-btn" data-ouvrir-dialog="dialog-logo"
                                aria-label="{{ $logo ? 'Modifier le logo de l’établissement' : 'Ajouter un logo' }}"
                                title="{{ $logo ? 'Modifier le logo' : 'Ajouter un logo' }}">
                                <x-public.icone nom="crayon"/>
                            </button>
                        @endif
                    </div>

                    {{-- Identité & statuts --}}
                    <div class="pp-identite">
                        <p class="pp-sur-titre">
                            {{ $mandat ? 'Gestion de la page publique' : 'Corriger la page' }}
                        </p>
                        <h1 id="pp-titre-page">{{ $ecole->name }}</h1>
                        <p class="pp-meta">
                            <span>{{ $lieuResume ?: 'Lieu à préciser' }}</span>
                            @if ($estPubliee)
                                <span class="pp-pill pp-pill-direct"><x-public.icone nom="coche"/>En ligne</span>
                            @else
                                <span class="pp-pill pp-pill-neutre">Pas encore en ligne</span>
                            @endif
                        </p>
                    </div>

                    {{-- Actions principales + menu popover secondaire --}}
                    <div class="pp-hero-actions">
                        @if ($estPubliee)
                            <a class="pp-btn" href="{{ $site->adressePublique() }}/">
                                <x-public.icone nom="oeil"/>
                                <span>Voir<span class="sr-only"> la page</span> en ligne</span>
                            </a>
                            <a class="pp-btn pp-btn-second" href="{{ $apercuUrl }}">
                                <span>Aperçu<span class="max-[23rem]:sr-only"> famille</span></span>
                            </a>
                        @elseif (! $mandat)
                            <a class="pp-btn" href="{{ Place::garder(route('admin.catalogue.publier.voir', $site)) }}">
                                <span>Préparer {{ $site->miseEnLigne() }}</span>
                            </a>
                        @endif

                        <button type="button" class="pp-btn pp-btn-discret pp-btn-icone"
                            popovertarget="pp-menu-plus"
                            aria-label="Plus d’actions pour la page publique"
                            title="Plus d’actions">⋯</button>

                        <div id="pp-menu-plus" popover class="pp-menu-popover">
                            @if ($peutIdentite)
                                <button type="button" data-ouvrir-dialog="dialog-identite">
                                    <x-public.icone nom="crayon"/>
                                    <span>Modifier l’identité</span>
                                </button>
                            @endif
                            @if ($mandat && $site->public_number)
                                <a href="{{ AdressesEcole::historique($site, $mandat) }}">
                                    <x-public.icone nom="horloge"/>
                                    <span>Historique des modifications</span>
                                </a>
                            @elseif (! $mandat)
                                <a href="{{ Place::garder(route('admin.historique', ['site' => $site->id])) }}">
                                    <x-public.icone nom="horloge"/>
                                    <span>Historique des modifications</span>
                                </a>
                                @if (! Place::portee(request()) && auth()->user()->peutEnInterne('decider'))
                                    <a href="{{ route('admin.catalogue.site', $site) }}">
                                        <x-public.icone nom="ecole"/>
                                        <span>Dossier de l’école</span>
                                    </a>
                                @endif
                            @endif
                            @if ($peutConfirmer)
                                <a href="{{ AdressesEcole::confirmer($site, $mandat) }}">
                                    <x-public.icone nom="coche"/>
                                    <span>Confirmer la page</span>
                                </a>
                            @endif
                            <a href="#pp-outils-partage">
                                <x-public.icone nom="partager"/>
                                <span>Affiche QR et partage</span>
                            </a>
                            @if ($retirable)
                                <a class="pp-menu-danger" href="#titre-retrait-urgent">
                                    <x-public.icone nom="alerte"/>
                                    <span>Retrait urgent (photo / numéro)</span>
                                </a>
                            @endif
                        </div>
                    </div>
                </div>

                {{-- Jauge de complétude + sélecteur multi-sites --}}
                <div class="pp-completude">
                    <div class="pp-jauge-bloc">
                        <div class="pp-jauge-tete">
                            <span><span class="sr-only">Complétude de la page publique · </span>{{ $completude['remplies'] }} sur {{ $completude['total'] }} rubriques</span>
                            <strong>{{ $completude['pourcent'] }}&nbsp;%</strong>
                        </div>
                        <div class="pp-jauge-piste" role="progressbar"
                            aria-valuenow="{{ $completude['pourcent'] }}" aria-valuemin="0" aria-valuemax="100"
                            aria-label="Complétude de la page publique">
                            <div class="pp-jauge-rempli" style="width:{{ $completude['pourcent'] }}%"></div>
                        </div>
                    </div>

                    @if ($mandat)
                        <p class="indication m-0">
                            @if ($modeDirect)
                                <strong>Mise à jour directe</strong> · Enregistrer publie vos modifications.
                            @else
                                @if (($etatPage['ton'] ?? null) === 'publie')<strong>{{ $etatPage['titre'] }}.</strong>@endif
                                NTanova relit les changements avant publication.
                            @endif
                        </p>
                    @elseif ($blocageRepresentation)
                        <x-ui.message><x-raison :phrase="$blocageRepresentation" :ecole="$site->institution_id"/></x-ui.message>
                    @elseif ($ecoleConfirme)
                        <p class="indication m-0">L’école confirme chaque correction avant qu’elle paraisse.</p>
                    @else
                        <p class="indication m-0">NTanova décide de la publication des corrections.</p>
                    @endif
                </div>

                @if ($mandat && $lieux->count() > 1)
                    <nav class="lieux-freres mt-3" aria-label="Vos lieux">
                        @foreach ($lieux as $lieu)
                            @if ($lieu->is($site))<strong aria-current="page">{{ $lieu->displayName($lieux) }}</strong>
                            @else<a href="{{ AdressesEcole::maPage($lieu, $mandat) }}">{{ $lieu->displayName($lieux) }}</a>@endif
                        @endforeach
                    </nav>
                @endif
            </div>
        </section>
    </x-slot:entete>

    <div class="pp-workspace">
        {{-- État d'attente (relecture, désaccord ou contrôle en cours) --}}
        @if ($etatPage && $etatPage['ton'] === 'attente')
            <section class="pp-carte etat-page" aria-label="Où en est votre page">
                <h2 class="m-0" data-ton="{{ $etatPage['ton'] }}"><x-public.icone nom="horloge"/>{{ $etatPage['titre'] }}</h2>
                <p class="m-0">{{ $etatPage['phrase'] }}</p>
            </section>
        @endif

        {{-- Alertes prioritaires (retraits urgents masqués, éléments à confirmer, ou suivis en attente) --}}
        @if ($masques)
            <div class="attention" role="status">
                @foreach ($masques as $phrase)
                    <p>{{ $phrase }}</p>
                @endforeach
                <p>NTanova traite {{ $mandat ? 'votre' : 'la' }} demande de retrait urgent en priorité.</p>
                @if ($estPubliee)
                    <p><a class="lien-compte" href="{{ $site->adressePublique() }}/">Vérifier sur la page publique</a></p>
                @endif
            </div>
        @endif

        @if ($aConfirmer->isNotEmpty() || $accordsAConfirmer->isNotEmpty())
            <section class="pp-carte" id="a-confirmer" aria-labelledby="titre-a-confirmer">
                <h2 id="titre-a-confirmer">À confirmer ({{ $aConfirmer->count() + $accordsAConfirmer->count() }})</h2>
                @foreach ($aConfirmer as $item)
                    @include($item instanceof ProgramProposal ? 'formations.suivi' : 'rubriques.suivi', ['relecture' => false, 'decision' => false, 'publication' => false])
                @endforeach
                @foreach ($accordsAConfirmer as $item)
                    <x-accord-a-confirmer :item="$item" :site="$site" :mandat="$mandat"/>
                @endforeach
            </section>
        @endif

        @if ($suivisUnifies !== [])
            <section class="pp-carte demandes-page" id="suivi" aria-labelledby="titre-demandes">
                <h2 id="titre-demandes">{{ $mandat ? 'Vos demandes' : 'Demandes en cours' }} ({{ count($suivisUnifies) }})</h2>
                <ul class="dossier">
                    @foreach ($suivisUnifies as $suivi)
                        <li>
                            <p>
                                @if ($suivi['urgent'])<x-ui.etat ton="urgent">Prioritaire · Urgent</x-ui.etat>@endif
                                <strong>{{ $suivi['titre'] }}</strong> · {{ $suivi['resume'] }}
                            </p>
                            <p class="demande-suite"><x-ui.etat :ton="$suivi['pastille']">{{ $suivi['etat'] }}</x-ui.etat> <span class="indication">{{ $suivi['date'] }}</span></p>
                            @if (filled($suivi['motif']))<p class="demande-motif">{{ $suivi['motif'] }}</p>@endif
                            @if (filled($suivi['revient'] ?? null))<p><strong>{{ $suivi['revient'] }}</strong></p>@endif
                            <p class="demande-gestes">
                                <a @class(['revoir' => $suivi['circuit'] === 'refus']) href="{{ $suivi['url'] }}">{{ $suivi['geste'] }}</a>
                                @if ($suivi['apercu_url'])<a href="{{ $suivi['apercu_url'] }}" aria-label="Prévisualiser cette modification : {{ $suivi['titre'] }}">Prévisualiser</a>@endif
                            </p>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if ($trafic)
            <details class="detail-fiche" data-trafic-site>
                <summary>Votre page sur 30 jours · {{ LireTrafic::enVues($trafic['vues']) }}</summary>
                <p class="indication">Les 30 derniers jours jusqu’à hier soir, heure de Brazzaville. Chaque ouverture compte, même si la personne revient.</p>
                <ul class="liste-nombres">
                    <li><span>Clics de contact ou d’itinéraire</span><strong>{{ LireTrafic::enNombre($trafic['contacts']) }}</strong></li>
                    <li><span>Partages ou copies du lien</span><strong>{{ LireTrafic::enNombre($trafic['partages']) }}</strong></li>
                </ul>
                <x-ui.clics-fiche :groupes="$trafic['details']"/>
            </details>
        @endif

        {{-- Espace à onglets accessibles (Modern Web Guidance `tabs`) --}}
        <div data-pp-tabs>
            <div class="pp-onglets-barre">
                <div class="pp-tablist" role="tablist" aria-label="Rubriques de la page publique">
                    <button type="button" class="pp-tab" role="tab" id="tab-tout"
                        aria-selected="true"
                        data-panel="tout" tabindex="0">
                        <x-public.icone nom="liste"/>
                        <span>Vue d’ensemble</span>
                        <span class="pp-tab-compteur">{{ $completude['total'] }}</span>
                    </button>
                    @foreach ($groupes as $titreGroupe => $lignesGroupe)
                        @php
                            $slug = Str::slug($titreGroupe);
                            $rempliesGroupe = count(array_filter($lignesGroupe, fn (array $l): bool => $l['valeur'] !== null));
                        @endphp
                        <button type="button" class="pp-tab" role="tab" id="tab-{{ $slug }}"
                            aria-selected="false"
                            data-panel="panel-{{ $slug }}" tabindex="-1">
                            <x-public.icone :nom="LignesDeMaPage::ICONES[$titreGroupe]"/>
                            <span>{{ $titresOnglets[$titreGroupe] ?? $titreGroupe }}</span>
                            <span class="pp-tab-compteur">{{ $rempliesGroupe }}/{{ count($lignesGroupe) }}</span>
                        </button>
                    @endforeach
                </div>
            </div>

            {{-- Groupes de cartes de rubriques (zéro duplication DOM, filtrés par les onglets) --}}
            <div class="pp-panneaux mt-4">
                @foreach ($groupes as $titreGroupe => $lignes)
                    @php
                        $slug = Str::slug($titreGroupe);
                    @endphp
                    <section id="panel-{{ $slug }}" role="tabpanel" aria-labelledby="tab-{{ $slug }}">
                        <div class="pp-col">
                        <div class="admin-options-tete">
                            <h2 id="groupe-{{ $slug }}" data-groupe class="m-0">
                                <x-public.icone :nom="LignesDeMaPage::ICONES[$titreGroupe]"/>
                                {{ $titreGroupe }}
                            </h2>
                        </div>
                        <div class="pp-grille">
                            @foreach ($lignes as $ligne)
                                @php
                                    $estVide = $ligne['valeur'] === null;
                                    $estDesactivee = (bool) ($ligne['desactivee'] ?? false);
                                    $icone = $iconesRubriques[$ligne['cle']] ?? 'liste';
                                    $dialogRapide = match (true) {
                                        $ligne['cle'] === 'identite' && $peutIdentite => 'dialog-identite',
                                        $ligne['cle'] === 'mot_direction' && $peutMot => 'dialog-mot',
                                        $ligne['cle'] === 'telephone' && $peutTelRapide => 'dialog-telephone',
                                        $ligne['cle'] === 'photos' && $peutPhotos => 'dialog-couverture',
                                        default => null,
                                    };
                                @endphp
                                <article @class(['pp-carte', 'est-vide' => $estVide && ! $estDesactivee, 'est-desactivee' => $estDesactivee])
                                    data-rubrique="{{ $ligne['cle'] }}" @if ($estVide) data-vide @endif>
                                    <div class="pp-carte-tete">
                                        <div class="pp-carte-titre-bloc">
                                            <span class="pp-carte-icone"><x-public.icone :nom="$icone"/></span>
                                            <div>
                                                <h3>{{ $ligne['titre'] }}</h3>
                                                @if ($estDesactivee)
                                                    <span class="pp-pill pp-pill-neutre">Option désactivée</span>
                                                @else
                                                    @foreach ($ligne['etats'] as $etat)
                                                        <x-ui.etat :ton="$etat['ton']">{{ $etat['libelle'] }}</x-ui.etat>
                                                    @endforeach
                                                @endif
                                            </div>
                                        </div>
                                        <div class="pp-carte-actions">
                                            @if ($dialogRapide && ! $estDesactivee)
                                                <button type="button" class="pp-btn-edition" data-ouvrir-dialog="{{ $dialogRapide }}"
                                                    aria-label="Édition rapide : {{ $ligne['titre'] }}">
                                                    <x-public.icone nom="crayon"/>
                                                    <span>Rapide</span>
                                                </button>
                                            @endif
                                            @if ($ligne['url'])
                                                <a class="pp-btn-edition" href="{{ $ligne['url'] }}">
                                                    <span>{{ $estVide ? 'Ajouter' : 'Modifier' }}</span>
                                                    <x-public.icone nom="chevron"/>
                                                </a>
                                            @endif
                                        </div>
                                    </div>

                                    @if ($ligne['valeur'] !== null)
                                        <p class="pp-carte-valeur">{{ $ligne['valeur'] }}</p>
                                    @else
                                        <p class="pp-carte-vide-texte">{{ $ligne['utilite'] }}</p>
                                    @endif

                                    @if ($ligne['motif'] || $ligne['qui'] || $ligne['date'])
                                        <div class="pp-carte-pied">
                                            <span>{{ $ligne['date'] ?? '' }}</span>
                                            @if ($ligne['motif'])<span>{{ $ligne['motif'] }}</span>@endif
                                            @if ($ligne['qui'])<span>{{ $ligne['qui'] }}</span>@endif
                                        </div>
                                    @endif
                                </article>
                            @endforeach
                        </div>
                        </div>
                    </section>
                @endforeach
            </div>
        </div>

        {{-- Outils, partage & historique --}}
        <section class="pp-carte" id="pp-outils-partage" aria-labelledby="titre-et-aussi">
            <h2 id="titre-et-aussi" class="m-0">Outils, affiche QR et historique</h2>
            <div class="lignes-courtes">
                @if ($peutConfirmer)
                    <x-ui.ligne href="{{ AdressesEcole::confirmer($site, $mandat) }}">
                        <strong>Confirmer la page</strong>
                        <span>Dire aux familles que tout est toujours exact</span>
                    </x-ui.ligne>
                @endif
                @if ($mandat && $site->public_number)
                    <x-ui.ligne href="{{ AdressesEcole::historique($site, $mandat) }}">
                        <strong>Historique des modifications</strong>
                        <span>Consulter toutes les mises à jour publiées sur cette page</span>
                    </x-ui.ligne>
                @elseif (! $mandat)
                    <x-ui.ligne href="{{ Place::garder(route('admin.historique', ['site' => $site->id])) }}">
                        <strong>Historique des modifications</strong>
                    </x-ui.ligne>
                @endif
            </div>
            <x-affiche-ecole :etat="$affiche" :site="$site"/>
        </section>

        {{-- Retrait urgent --}}
        @if ($retirable)
            <section class="pp-carte retrait-urgent" aria-labelledby="titre-retrait-urgent">
                <h2 id="titre-retrait-urgent" class="m-0">Demander un retrait urgent</h2>
                <p class="m-0">La photo ou le numéro disparaît de la page dès l’envoi.</p>
                @if (filled($telephoneRetirable))
                    <details id="retrait-numero" @if ($retraitOuvert === 'telephone') open @endif>
                        <summary>Retirer le numéro {{ TelephoneCongo::lisible($telephoneRetirable) ?? $telephoneRetirable }}</summary>
                        <form method="post" action="{{ $urgentUrl }}" aria-label="Retrait urgent du numéro public">
                            @csrf
                            <input type="hidden" name="rubrique" value="telephone">
                            <input type="hidden" name="cible" value="{{ $telephoneRetirable }}">
                            <x-ui.champ nom="motif" id="urgent-tel-motif" libelle="Pourquoi retirer ce numéro en urgence ?" lignes="2" :fautif="old('rubrique') === 'telephone'" minlength="3" maxlength="500" required>{{ old('rubrique') === 'telephone' ? old('motif') : '' }}</x-ui.champ>
                            <button type="submit" value="retirer">Retirer le numéro en urgence</button>
                        </form>
                    </details>
                @endif
                @if ($mediasRetirables->isNotEmpty())
                    <details id="retrait-photo" @if ($retraitOuvert === 'photos') open @endif>
                        <summary>Retirer une photo</summary>
                        <form method="post" action="{{ $urgentUrl }}" aria-label="Retrait urgent d’une photo" data-retrait-photo>
                            @csrf
                            <input type="hidden" name="rubrique" value="photos">
                            <fieldset class="choix-photos">
                                <legend>Quelle photo retirer ?</legend>
                                @if (old('rubrique') === 'photos')<x-erreur champ="cible"/>@endif
                                @foreach ($mediasRetirables as $media)
                                    <label class="choix-photo">
                                        <input type="radio" name="cible" value="{{ $media->id }}" required @checked(old('cible') === $media->id)>
                                        @if ($estPubliee)<img src="{{ route('annuaire.media', [$site->public_number, $media->public_code, 'apercu']) }}" alt="{{ $media->alt_text }}" width="{{ $media->width }}" height="{{ $media->height }}" loading="lazy">@endif
                                        <span class="nom-photo">{{ $nomsDesPhotos[$media->id] }}
                                            @if ($media->caption || isset(ContenuRubrique::SUJETS_MEDIA[$media->subject]))<span class="indication">{{ $media->caption ?: ContenuRubrique::SUJETS_MEDIA[$media->subject] }}</span>@endif
                                            @if ($media->taken_at)<span class="indication">Prise le {{ Enseignement::date($media->taken_at) }}</span>@endif
                                        </span>
                                    </label>
                                @endforeach
                            </fieldset>
                            <x-ui.champ nom="motif" id="urgent-photo-motif" libelle="Pourquoi retirer cette photo en urgence ?" lignes="2" :fautif="old('rubrique') === 'photos'" minlength="3" maxlength="500" required>{{ old('rubrique') === 'photos' ? old('motif') : '' }}</x-ui.champ>
                            <div class="photo-choisie" role="status" data-photo-choisie hidden><p>Cette photo part tout de suite&nbsp;:<br><strong></strong></p></div>
                            <button type="submit" value="retirer">Retirer cette photo en urgence</button>
                        </form>
                    </details>
                @endif
            </section>
            @vite('resources/js/retrait-photo.js')
        @endif
    </div>

    {{-- =====================================================================
         Modales natives `<dialog>` d'édition rapide (Modern Web Guidance)
         ===================================================================== --}}
    @if ($peutPhotos)
        <dialog id="dialog-couverture" class="pp-dialog" closedby="any" aria-labelledby="titre-dialog-couverture">
            <form method="post" enctype="multipart/form-data" action="{{ AdressesEcole::rubriqueEnregistrer($site, 'photos', $mandat) }}">
                @csrf
                <input type="hidden" name="retour_hub" value="1">
                <input type="hidden" name="kind" value="cover">
                <div class="pp-dialog-tete">
                    <h1 id="titre-dialog-couverture">Photo de couverture</h1>
                    <button type="button" class="pp-dialog-fermer" data-fermer-dialog aria-label="Fermer"><x-public.icone nom="fermer"/></button>
                </div>
                <div class="pp-dialog-corps">
                    <div class="pp-dropzone" data-pp-dropzone data-placeholder="Glissez une image ici ou cliquez pour choisir (JPG, PNG, WebP · {{ ContenuRubrique::photoMo() }} Mo max)">
                        <img class="pp-dropzone-apercu" alt="Aperçu de la nouvelle couverture">
                        <strong>Choisir une photo de couverture</strong>
                        <span class="pp-dropzone-meta">Glissez une image ici ou cliquez pour choisir (JPG, PNG, WebP · {{ ContenuRubrique::photoMo() }} Mo max)</span>
                        <input type="file" name="fichier" accept="{{ implode(',', ContenuRubrique::FORMATS_PHOTO) }}" required aria-label="Image de couverture">
                    </div>
                    <div>
                        <label for="dlg-cov-subject">Ce que montre la photo</label>
                        <select id="dlg-cov-subject" name="subject">
                            @foreach (ContenuRubrique::SUJETS_MEDIA as $cleSujet => $libSujet)
                                <option value="{{ $cleSujet }}" @selected($cleSujet === 'batiment')>{{ $libSujet }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="dlg-cov-caption">Légende (facultative)</label>
                        <input id="dlg-cov-caption" type="text" name="caption" maxlength="160" placeholder="Façade principale de l’établissement">
                    </div>
                    <label>
                        <input type="checkbox" name="controle_personnes" value="1" required>
                        Aucun enfant ni personne reconnaissable, et photo autorisée pour cette page.
                    </label>
                </div>
                <div class="pp-dialog-pied">
                    <button type="button" class="pp-btn pp-btn-discret" data-fermer-dialog>Annuler</button>
                    <button type="submit" class="pp-btn">{{ $modeDirect ? 'Enregistrer et publier' : 'Envoyer pour vérification' }}</button>
                </div>
            </form>
        </dialog>
    @endif

    @if ($peutPhotos && $peutCommun)
        <dialog id="dialog-logo" class="pp-dialog" closedby="any" aria-labelledby="titre-dialog-logo">
            <form method="post" enctype="multipart/form-data" action="{{ AdressesEcole::rubriqueEnregistrer($site, 'photos', $mandat) }}">
                @csrf
                <input type="hidden" name="retour_hub" value="1">
                <input type="hidden" name="kind" value="logo">
                <input type="hidden" name="subject" value="logo">
                <div class="pp-dialog-tete">
                    <h1 id="titre-dialog-logo">Logo de l’établissement</h1>
                    <button type="button" class="pp-dialog-fermer" data-fermer-dialog aria-label="Fermer"><x-public.icone nom="fermer"/></button>
                </div>
                <div class="pp-dialog-corps">
                    <div class="pp-dropzone" data-pp-dropzone data-placeholder="Image carrée recommandée (JPG, PNG ou WebP · {{ ContenuRubrique::photoMo() }} Mo max)">
                        <img class="pp-dropzone-apercu" alt="Aperçu du nouveau logo">
                        <strong>Choisir le logo officiel</strong>
                        <span class="pp-dropzone-meta">Image carrée recommandée (JPG, PNG ou WebP · {{ ContenuRubrique::photoMo() }} Mo max)</span>
                        <input type="file" name="fichier" accept="{{ implode(',', ContenuRubrique::FORMATS_PHOTO) }}" required aria-label="Fichier du logo">
                    </div>
                    <label>
                        <input type="checkbox" name="controle_personnes" value="1" required>
                        Je confirme que ce logo est officiel et autorisé pour l’établissement.
                    </label>
                </div>
                <div class="pp-dialog-pied">
                    <button type="button" class="pp-btn pp-btn-discret" data-fermer-dialog>Annuler</button>
                    <button type="submit" class="pp-btn">{{ $modeDirect ? 'Enregistrer le logo' : 'Envoyer pour vérification' }}</button>
                </div>
            </form>
        </dialog>
    @endif

    @if ($peutIdentite)
        <dialog id="dialog-identite" class="pp-dialog" closedby="any" aria-labelledby="titre-dialog-identite">
            <form method="post" action="{{ AdressesEcole::rubriqueEnregistrer($site, 'identite', $mandat) }}">
                @csrf
                <input type="hidden" name="retour_hub" value="1">
                <div class="pp-dialog-tete">
                    <h1 id="titre-dialog-identite">Identité et liens</h1>
                    <button type="button" class="pp-dialog-fermer" data-fermer-dialog aria-label="Fermer"><x-public.icone nom="fermer"/></button>
                </div>
                <div class="pp-dialog-corps">
                    @if ($peutCommun)
                        <div>
                            <label for="dlg-id-name">Nom officiel de l’établissement</label>
                            <input id="dlg-id-name" type="text" name="name" maxlength="160" required value="{{ $ecole->name }}">
                        </div>
                        <div>
                            <label for="dlg-id-acronym">Sigle (facultatif)</label>
                            <input id="dlg-id-acronym" type="text" name="acronym" maxlength="24" value="{{ $ecole->acronym }}">
                        </div>
                        <div>
                            <label for="dlg-id-kind">Statut</label>
                            <select id="dlg-id-kind" name="kind">
                                @foreach (Enseignement::TYPES as $cleType => $libType)
                                    <option value="{{ $cleType }}" @selected($ecole->kind === $cleType)>{{ $libType }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    <div>
                        <label for="dlg-id-label">Nom du site ou campus (facultatif)</label>
                        <input id="dlg-id-label" type="text" name="label" maxlength="120" value="{{ $site->label }}" placeholder="Ex. Campus Centre">
                    </div>
                    @if ($peutCommun)
                        <div>
                            <label for="dlg-id-web">Site web (facultatif)</label>
                            <input id="dlg-id-web" type="url" name="website_url" value="{{ $ecole->website_url }}" placeholder="https://...">
                        </div>
                        <div>
                            <label for="dlg-id-fb">Page Facebook https:// (facultative)</label>
                            <input id="dlg-id-fb" type="url" name="facebook_url" value="{{ $ecole->facebook_url }}" placeholder="https://facebook.com/...">
                        </div>
                        <input type="hidden" name="facebook_public" value="0">
                        <label>
                            <input type="checkbox" name="facebook_public" value="1" @checked($ecole->facebook_public)>
                            Afficher le lien Facebook sur la page publique
                        </label>
                    @endif
                </div>
                <div class="pp-dialog-pied">
                    <button type="button" class="pp-btn pp-btn-discret" data-fermer-dialog>Annuler</button>
                    <button type="submit" class="pp-btn">{{ $modeDirect ? 'Enregistrer et publier' : 'Envoyer pour vérification' }}</button>
                </div>
            </form>
        </dialog>
    @endif

    @if ($peutMot)
        <dialog id="dialog-mot" class="pp-dialog" closedby="any" aria-labelledby="titre-dialog-mot">
            <form method="post" action="{{ AdressesEcole::rubriqueEnregistrer($site, 'mot_direction', $mandat) }}">
                @csrf
                <input type="hidden" name="retour_hub" value="1">
                <input type="hidden" name="statement_stated_on" value="{{ $jour }}">
                <div class="pp-dialog-tete">
                    <h1 id="titre-dialog-mot">Mot de la direction</h1>
                    <button type="button" class="pp-dialog-fermer" data-fermer-dialog aria-label="Fermer"><x-public.icone nom="fermer"/></button>
                </div>
                <div class="pp-dialog-corps">
                    <p class="indication">Présentez brièvement votre établissement aux parents et élèves (600 caractères maximum).</p>
                    <div>
                        <label for="dlg-mot-body">Texte publié sur la page</label>
                        <textarea id="dlg-mot-body" name="statement_body" rows="5" maxlength="600" required>{{ $site->statement_body }}</textarea>
                    </div>
                </div>
                <div class="pp-dialog-pied">
                    <button type="button" class="pp-btn pp-btn-discret" data-fermer-dialog>Annuler</button>
                    <button type="submit" class="pp-btn">{{ $modeDirect ? 'Enregistrer et publier' : 'Envoyer pour vérification' }}</button>
                </div>
            </form>
        </dialog>
    @endif

    @if ($peutTelRapide)
        <dialog id="dialog-telephone" class="pp-dialog" closedby="any" aria-labelledby="titre-dialog-tel">
            <form method="post" action="{{ AdressesEcole::accordsDonner($site, RubriquePublique::Telephone, $mandat) }}">
                @csrf
                <input type="hidden" name="retour_hub" value="1">
                <input type="hidden" name="preuve" value="{{ $preuveTelephone }}">
                <div class="pp-dialog-tete">
                    <h1 id="titre-dialog-tel">Numéro de téléphone public</h1>
                    <button type="button" class="pp-dialog-fermer" data-fermer-dialog aria-label="Fermer"><x-public.icone nom="fermer"/></button>
                </div>
                <div class="pp-dialog-corps">
                    <div>
                        <label for="dlg-tel-num">Numéro de l’établissement (Congo)</label>
                        <input id="dlg-tel-num" type="tel" name="numero" maxlength="32" required
                            value="{{ $presentation['telephone'] ? RubriquePublique::Telephone->affichage($presentation['telephone']) : '' }}"
                            placeholder="06 000 00 00">
                    </div>
                    <p class="indication">Écrivez un numéro officiel de l’école sans indicatif (+242). Ne renseignez pas de numéro personnel.</p>
                    <label>
                        <input type="checkbox" name="accord" value="1" required>
                        J’autorise la publication de ce numéro pour {{ $pourQui }}.
                    </label>
                </div>
                <div class="pp-dialog-pied">
                    <button type="button" class="pp-btn pp-btn-discret" data-fermer-dialog>Annuler</button>
                    <button type="submit" class="pp-btn">{{ $modeDirect ? 'Publier ce numéro' : 'Envoyer pour vérification' }}</button>
                </div>
            </form>
        </dialog>
    @endif
</x-mise-en-page>
