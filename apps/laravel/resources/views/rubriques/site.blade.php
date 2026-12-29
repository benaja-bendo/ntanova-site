@use('App\Actions\Ecoles\VerifierRepresentationSite')
@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Actions\Pages\PublierBrouillon')
@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Actions\Rubriques\ElementRubrique')
@use('App\Enums\Publication')
@use('App\Models\CampusSectionProposal')
@use('App\Models\PageProposal')
@use('App\Models\SchoolReportPhoto')
@use('App\Support\AdressesEcole')
@use('App\Support\Demandes\Place')
@use('App\Support\Enseignement')
@php
    $titre = CampusSectionProposal::RUBRIQUES[$rubrique] ?? 'Information';
    // Ouvert depuis le dossier d'une école : chaque geste, chaque lien y ramène.
    $garder = fn (string $adresse): string => $mandat ? $adresse : Place::garder($adresse);
    $routeMaPage = $garder(AdressesEcole::maPage($site, $mandat));
    $lienEnregistrer = fn (string $cle): string => $garder(AdressesEcole::rubriqueEnregistrer($site, $cle, $mandat));
    $lienRetirer = fn (string $cle): string => $garder(AdressesEcole::rubriqueRetirer($site, $cle, $mandat));
    $desaccord = DesaccordOuvert::sur($site);
    $enLigne = $site->publication === Publication::Publiee && $site->public_number;
    // Sans compte d'école, le fondateur prépare puis publie lui-même : ses boutons le disent.
    $seul = $peutPublierFondateur && $sansRepresentation && in_array($rubrique, PublierBrouillon::RUBRIQUES_ADMISSIBLES, true);
    $publieSeul = $enLigne && $seul;
    $modeDirect = $mandat !== null && $site->peutPublierDirectement($mandat->estIntervention());
    $boutonEnvoi = match (true) {
        $modeDirect => 'Enregistrer et publier',
        (bool) $mandat => 'Envoyer pour vérification',
        $ecoleConfirme => 'Envoyer à l’école',
        $publieSeul => 'Voir ce que ça donne',
        $seul && $site->publication === Publication::Brouillon => 'Enregistrer',
        default => 'Envoyer en relecture',
    };
    $boutonRetrait = ($modeDirect || $publieSeul) ? 'Retirer de la page' : 'Demander le retrait';
    $ecole = $site->institution;
    $cyclesActifs = $site->cycles->pluck('cycle')->all();
    $languesActives = $site->teaching_languages ?? [];
    $horairesActifs = $site->shifts ?? [];
    // Après un refus, chaque formulaire rend tout ce qui a été écrit ; sinon, la demande de NTanova qui attend, puis ce que dit la page.
    $repris = session()->has('saisie_rendue');
    $depart = fn (string $champ, mixed $enLigne): mixed => array_key_exists($champ, $attente) ? $attente[$champ] : $enLigne;
    $saisi = function (string $champ, mixed $enLigne = null) use ($repris, $depart): ?string {
        $valeur = $repris ? old($champ) : $depart($champ, $enLigne);

        return is_scalar($valeur) ? (string) $valeur : null;
    };
    $coches = fn (string $champ, array $enLigne = []): array => $repris ? (array) old($champ) : $depart($champ, $enLigne);
    // Une année d'admission déjà affichée se corrige à partir de ce que la page en dit.
    $dossierModifie = $rubrique === 'admissions'
        ? collect($site->admissions ?? [])->firstWhere('school_year', $saisi('target_key', request()->query('modifier') ?? $reprise['cible'] ?? null) ?? '')
        : null;
    // Un dossier d'admission refusé se reprend en entier, à la place de celui que la page montre.
    $dossierDepart = $reprise ? $attente : $dossierModifie;
    $autresSitesCommuns = \App\Models\Campus::query()->active()
        ->where('institution_id', $site->institution_id)
        ->whereKeyNot($site->id)
        ->get(['label', 'city', 'public_number']);
    $directionPresente = $mandat && ! $peutCommun && $site->aUneDirection();
    // Le logo a son écran court : un fichier, une case, un bouton.
    $ecranLogo = $mandat && $peutCommun && $rubrique === 'photos' && ($repris ? old('kind') === 'logo' : request()->query('envoi') === 'logo');
@endphp
<x-mise-en-page :mandat="$mandat" :titre="$titre" :ecole="$site->institution"
    :retour="$mandat ? ['adresse' => $routeMaPage, 'libelle' => 'Page publique'] : Place::retour(route('admin.catalogue.site', $site), 'Dossier de l’école')">
    @if ($mandat)
        <x-contexte :mandat="$mandat" :site="$site"/>
    @else
        <p class="contexte"><strong>{{ $ecole->name }}</strong>@if ($site->label) · {{ $site->label }}@endif · {{ $site->public_number ? 'nº '.$site->public_number : 'Brouillon (non publié)' }}</p>
    @endif
    <nav aria-label="Autour de cette rubrique">
        @if ($enLigne)
            <a href="{{ $site->adressePublique() }}/">Voir la page publique</a>
        @elseif (! $mandat)
            <a href="{{ $garder(route('admin.catalogue.publier.voir', $site)) }}">Préparer {{ $site->miseEnLigne() }}</a>
        @endif
        <a href="#suivi">{{ $mandat ? 'Vos demandes' : 'Suivi des propositions' }}</a>
        @unless ($mandat)
            @if (($venue = Place::portee(request())) && $venue->dossier === null)<a href="{{ Place::garder(route('admin.catalogue.site', $site)) }}">Dossier de l’école</a>@endif
            <a href="{{ route('admin.rubriques.index') }}">Toutes les rubriques</a>
        @endunless
    </nav>

    @unless ($mandat)
    <details class="detail-fiche">
    <summary>Changer de rubrique</summary>
    <nav class="filtres" aria-label="Toutes les rubriques de ce site">
        @foreach (array_diff_key(CampusSectionProposal::RUBRIQUES, $motFerme && $rubrique !== 'mot_direction' && blank($site->statement_body) ? ['mot_direction' => true] : []) as $cle => $libelle)
            @if ($cle === $rubrique)
                <strong aria-current="page">{{ $libelle }}</strong>
            @else
                <a href="{{ $garder(AdressesEcole::rubrique($site, $cle, $mandat)) }}">{{ $libelle }}</a>
            @endif
        @endforeach
    </nav>
    </details>
    @endunless

    @if (! $mandat && $ecoleConfirme)<x-avant-correction :site="$site" attend/>@endif

    @if ($blocage)<x-ui.message><x-raison :phrase="$blocage" :ecole="$site->institution_id"/></x-ui.message>@endif

    <div class="pp-rubrique-grille">
    <div class="pp-rubrique-apercu">
    <h2 class="mt-0">{{ $enLigne ? 'Actuellement publié' : 'Dans le brouillon' }}</h2>
    @if ($rubrique === 'identite')
        <article class="dossier">
            <p><strong>Établissement :</strong> {{ $ecole->name }}@if ($ecole->acronym) ({{ $ecole->acronym }})@endif · {{ Enseignement::TYPES[$ecole->kind] ?? 'Statut non indiqué' }}</p>
            @if ($site->label)<p><strong>Nom du lieu :</strong> {{ $site->label }}</p>@endif
            @if ($ecole->founded_year)<p><strong>Année de fondation :</strong> {{ $ecole->founded_year }}</p>@endif
            @if ($ecole->website_url)<p><strong>Site web :</strong> {{ $ecole->website_url }}</p>@endif
            @if ($ecole->facebook_url)<p><strong>Facebook :</strong> {{ $ecole->facebook_url }} ({{ $ecole->facebook_public ? 'affiché' : 'masqué' }})</p>@endif
        </article>
    @elseif ($rubrique === 'localisation')
        <article class="dossier">
            <p><strong>Lieu :</strong> {{ implode(' · ', array_filter([$site->city, $site->district, $site->neighbourhood])) ?: 'Non renseigné' }}</p>
            <p><strong>Repère :</strong> {{ $site->landmark ?: 'Aucun repère renseigné' }}</p>
            @if ($site->latitude !== null && $site->longitude !== null)
                <p><strong>Position GPS :</strong> {{ $site->latitude }}, {{ $site->longitude }} ({{ ContenuRubrique::SOURCES_POSITION[$site->position_source] ?? 'Origine non précisée' }})</p>
            @endif
        </article>
    @elseif ($rubrique === 'enseignement')
        <article class="dossier">
            <p><strong>Niveaux :</strong> {{ $cyclesActifs !== [] ? implode(', ', array_map(fn ($c) => Enseignement::CYCLES[$c] ?? $c, $cyclesActifs)) : 'Aucun' }}</p>
            <p><strong>Langues :</strong> {{ $languesActives !== [] ? implode(', ', array_map(fn ($l) => ContenuRubrique::LANGUES[$l] ?? $l, $languesActives)) : 'Non renseignées' }}</p>
            <p><strong>Horaires :</strong> {{ $horairesActifs !== [] ? implode(', ', array_map(fn ($h) => PageProposal::HORAIRES[$h] ?? $h, $horairesActifs)) : 'Non renseignés' }}</p>
            @if ($site->curriculum_note)<p><strong>Précision :</strong> {{ $site->curriculum_note }}</p>@endif
        </article>
    @elseif ($rubrique === 'equipements')
        <article class="dossier">
            @forelse ($site->facts ?? [] as $fait)
                <p><strong>{{ $fait['label'] ?? (ContenuRubrique::EQUIPEMENTS[$fait['key'] ?? ''] ?? ($fait['key'] ?? '')) }}</strong> : {{ ElementRubrique::etatEquipement($fait) }}@if (!empty($fait['note'])) · {{ $fait['note'] }}@endif{{ isset(ElementRubrique::SOURCES[$fait['source'] ?? '']) ? ' · '.ElementRubrique::SOURCES[$fait['source']] : '' }}</p>
            @empty
                <x-ui.vide>Aucun équipement renseigné pour le moment.</x-ui.vide>
            @endforelse
        </article>
    @elseif ($rubrique === 'places_effectifs')
        <article class="dossier">
            @foreach (['openings' => 'Places affichées', 'class_sizes' => 'Effectifs affichés'] as $liste => $libelle)
                <p><strong>{{ $libelle }} :</strong> {{ $site->{'show_'.$liste.'_public'} ? 'Oui' : 'Non' }}</p>
                @if ($site->$liste)
                    <ul>
                        @foreach (ElementRubrique::textesPlaces($liste, $site->$liste) as $texte)
                            <li>{{ $texte }}</li>
                        @endforeach
                    </ul>
                @endif
            @endforeach
        </article>
    @elseif ($rubrique === 'mot_direction')
        @if (filled($site->statement_body))
            <article class="dossier">
                <blockquote>{{ $site->statement_body }}</blockquote>
                <p class="indication">Déclaré le {{ Enseignement::date($site->statement_stated_on) }}</p>
                @if ($peutCommun)
                    @if (in_array('mot', $retraitsDemandes, true))<p><x-ui.etat>Retrait demandé</x-ui.etat></p>@else<form method="post" action="{{ $lienRetirer('mot_direction') }}">
                        @csrf
                        <input type="hidden" name="cible" value="mot">
                        <button type="submit" value="retirer">{{ $boutonRetrait }}</button>
                    </form>@endif
                @endif
            </article>
        @else
            <x-ui.vide>Aucun mot de la direction publié pour le moment.</x-ui.vide>
        @endif
    @elseif ($rubrique === 'photos')
        @php
            $medias = $ecranLogo ? $ecole->media->where('kind', 'logo') : $ecole->media->concat($site->media);
        @endphp
        @forelse ($medias as $media)
            @php
                $estMasquee = in_array($media->id, $mediasMasques ?? [], true);
            @endphp
            <article class="dossier photo-en-ligne">
                <p>
                    <strong>{{ ContenuRubrique::GENRES_MEDIA[$media->kind] ?? ($media->kind === 'signboard' ? 'Photo d’enseigne' : $media->kind) }}</strong>@if ($media->caption) · {{ $media->caption }}@endif
                    @if ($estMasquee)<x-ui.etat ton="urgent">Masquée en public · Retrait urgent en relecture</x-ui.etat>@endif
                </p>
                @if (! $estMasquee && $enLigne)
                    <p><img src="{{ route('annuaire.media', [$site->public_number, $media->public_code, 'apercu']) }}" alt="{{ $media->alt_text ?: ($media->caption ?: 'Photo') }}" width="220"></p>
                @endif
                @if ($cacheEnLigne && ! $estMasquee && $enLigne)<x-masques :$site :$media/>@endif
                @if (! $estMasquee && in_array($media->id, $retraitsDemandes, true))
                    <p><x-ui.etat>Retrait demandé</x-ui.etat></p>
                @elseif (! $estMasquee && ($media->kind !== 'logo' || $peutCommun))
                    <form method="post" action="{{ $lienRetirer('photos') }}">
                        @csrf
                        <input type="hidden" name="cible" value="{{ $media->id }}">
                        <button type="submit" value="retirer">{{ $publieSeul ? 'Retirer cette photo' : $boutonRetrait }}</button>
                    </form>
                @endif
            </article>
        @empty
            <x-ui.vide>{{ $ecranLogo ? 'Aucun logo publié pour l’instant.' : 'Aucune photo ou logo publié sur ce site.' }}</x-ui.vide>
        @endforelse
        @if ($photosReleve->isNotEmpty())
            <h2 id="photos-releve">Photos prises par le relais</h2>
            <p class="indication">Elles restent privées tant que tu n’en choisis pas une.</p>
            @foreach ($photosReleve as $photo)
                <article class="dossier photo-a-choisir" id="releve-{{ $photo->id }}">
                    <img src="{{ route('admin.signalements.photo', [$photo->school_report_id, $photo]) }}" width="{{ $photo->width }}" height="{{ $photo->height }}" loading="lazy" alt="{{ SchoolReportPhoto::ROLES[$photo->role] }}">
                    <form method="post" action="{{ $garder(route('admin.rubriques.photo-releve', [$site, $photo])) }}">
                        @csrf
                        <p><strong>{{ SchoolReportPhoto::ROLES[$photo->role] }}</strong><br><span class="indication">Prise sur place le {{ Enseignement::date($photo->taken_at) }}</span></p>
                        <x-erreur :champ="'releve-'.$photo->id" viser/>
                        <x-ui.confirmation name="controle_personnes">Sans enfant ni personne reconnaissable (obligatoire)</x-ui.confirmation>
                        <button name="kind" value="cover">Utiliser comme couverture</button>
                        <button name="kind" value="gallery" class="secondaire">Ajouter à la galerie</button>
                    </form>
                </article>
            @endforeach
        @endif
    @elseif ($rubrique === 'admissions')
        @forelse ($site->admissions ?? [] as $dossier)
            <article class="dossier">
                <h3 class="mt-0">{{ $dossier['school_year'] ?? '' }}</h3>
                @if (!empty($dossier['where_to_apply']))<p>{{ $dossier['where_to_apply'] }}</p>@endif
                @if ($dossier['on_site_only'] ?? false)<p>Dépôt sur place uniquement.</p>@endif
                <p>Déclarée le {{ Enseignement::date($dossier['declared_on'] ?? null) }}, {{ ElementRubrique::SOURCES[$dossier['source'] ?? 'ecole'] }}</p>
                <p><x-ui.bouton href="{{ request()->fullUrlWithQuery(['modifier' => $dossier['school_year'] ?? '', 'suivi' => null]) }}#formulaire-rubrique" second>Modifier</x-ui.bouton></p>
                @if (in_array($dossier['school_year'] ?? '', $retraitsDemandes, true))<p><x-ui.etat>Retrait demandé</x-ui.etat></p>@else<form method="post" action="{{ $lienRetirer('admissions') }}">
                    @csrf
                    <input type="hidden" name="cible" value="{{ $dossier['school_year'] ?? '' }}">
                    <button type="submit" value="retirer">{{ $boutonRetrait }}</button>
                </form>@endif
            </article>
        @empty
            <x-ui.vide>Aucune admission publiée pour le moment.</x-ui.vide>
        @endforelse
    @elseif ($rubrique === 'agrements')
        @forelse ($site->accreditations ?? [] as $acte)
            <article class="dossier">
                <p><strong>{{ ($acte['custom_kind'] ?? null) ?: (ContenuRubrique::GENRES_AGREMENT[$acte['kind'] ?? ''] ?? 'Référence') }}</strong> · {{ $acte['reference'] ?? '' }}</p>
                <p>{{ $acte['source_label'] ?? '' }}@if (!empty($acte['issued_on'])) · {{ Enseignement::date($acte['issued_on']) }}@endif</p>
                @if (in_array(ContenuRubrique::cleAgrement($acte), $retraitsDemandes, true))<p><x-ui.etat>Retrait demandé</x-ui.etat></p>@else<form method="post" action="{{ $lienRetirer('agrements') }}">
                    @csrf
                    <input type="hidden" name="cible" value="{{ ContenuRubrique::cleAgrement($acte) }}">
                    <button type="submit" value="retirer">{{ $boutonRetrait }}</button>
                </form>@endif
            </article>
        @empty
            <x-ui.vide>Aucune référence administrative publiée pour le moment.</x-ui.vide>
        @endforelse
    @elseif ($rubrique === 'actualites')
        @forelse ($site->posts ?? [] as $article)
            <article class="dossier">
                <h3 class="mt-0">{{ $article['title'] ?? '' }}</h3>
                <p>{{ $article['body'] ?? '' }}</p>
                <p>Publiée le {{ Enseignement::date($article['published_on'] ?? null) }}</p>
                @if (in_array(ContenuRubrique::cleActualite($article), $retraitsDemandes, true))<p><x-ui.etat>Retrait demandé</x-ui.etat></p>@else<form method="post" action="{{ $lienRetirer('actualites') }}">
                    @csrf
                    <input type="hidden" name="cible" value="{{ ContenuRubrique::cleActualite($article) }}">
                    <button type="submit" value="retirer">{{ $boutonRetrait }}</button>
                </form>@endif
            </article>
        @empty
            <x-ui.vide>Aucune actualité publiée pour le moment.</x-ui.vide>
        @endforelse
    @endif
    </div>

    <div class="pp-rubrique-edition">
    @if ($rubrique === 'mot_direction' && $motFerme)
        <p>{{ VerifierRepresentationSite::MOT_SANS_COMPTE }}</p>
        <x-erreur champ="rubrique" viser/>
    @elseif ($rubrique === 'mot_direction' && ! $peutCommun)
        {{-- Un formulaire qui finirait en refus ne se montre pas. --}}
        <section class="dossier" id="qui-ecrit" aria-labelledby="formulaire-rubrique">
            <h2 id="formulaire-rubrique">Qui peut écrire ce mot ?</h2>
            @if ($autresSitesCommuns->isNotEmpty())
                <p>Ce mot paraît sur la page de chaque lieu de l’école. Seule la direction de toute l’école peut l’écrire.</p>
            @else
                <p>Seule la direction peut l’écrire.</p>
            @endif
            @if ($directionPresente)
                <p>Donnez-lui votre texte : elle l’enverra depuis « Page publique », rubrique « Mot de la direction ».</p>
            @else
                <p>Personne ne représente encore {{ $autresSitesCommuns->isNotEmpty() ? 'toute l’école' : 'l’école' }} ici. NTanova peut ouvrir cet accès à la bonne personne. <a href="{{ route('contact') }}">Écrire à NTanova</a></p>
            @endif
        </section>
    @else
    <h2 id="formulaire-rubrique" class="mt-0">{{ $ecranLogo ? 'Envoyer un logo' : ($dossierModifie ? 'Modifier '.$dossierModifie['school_year'] : ($mandat ? 'Ajouter ou mettre à jour' : 'Proposer un ajout ou une mise à jour')) }}</h2>
    @if ($ecoleConfirme && ! $desaccord)
        <p>Cette école a un compte : tu prépares, elle confirme, puis tu publies.</p>
        @if ($personneNeRepond)
            <x-ui.message>Personne ne peut répondre pour cette école aujourd’hui. Ta correction attendra, puis se fermera sans rien changer.</x-ui.message>
        @endif
    @endif
    <x-avant-envoi :desaccord="$mandat && $desaccord"/>
    @if ($annonceAttente && ! $errors->has('rubrique'))<x-ui.message>{{ $annonceAttente }}</x-ui.message>@endif
    <x-erreur champ="rubrique" viser/>
    @if ($reprise)<x-reprise :le="$reprise['le']" :motif="$reprise['motif']" :photo="$rubrique === 'photos'"/>@endif
    @if ($rubrique === 'identite')
        <form method="post" action="{{ $lienEnregistrer('identite') }}" aria-labelledby="formulaire-rubrique" @if ($repris) data-non-envoye @endif>
            @csrf
            <label for="id-label">Nom du lieu</label>
            <input id="id-label" type="text" name="label" maxlength="120" placeholder="Ex. Campus Centre" value="{{ $saisi('label', $site->label) }}">
            <x-erreur champ="label" viser/>
            @if ($peutCommun)
                <fieldset class="mt-4">
                    <legend>Informations communes à tout l’établissement</legend>
                    @if ($autresSitesCommuns->isNotEmpty())
                        <p class="indication"><strong>Sites également affectés :</strong> {{ $autresSitesCommuns->map(fn ($s) => $s->nomEtVille($autresSitesCommuns))->implode(' ; ') }}.</p>
                    @endif
                    <label for="id-name">Nom officiel <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
                    <input id="id-name" type="text" name="name" maxlength="160" value="{{ $saisi('name', $ecole->name) }}" required>
                    <x-erreur champ="name" viser/>
                    <label for="id-acronym">Sigle</label>
                    <input id="id-acronym" type="text" name="acronym" maxlength="24" value="{{ $saisi('acronym', $ecole->acronym) }}">
                    <x-erreur champ="acronym" viser/>
                    <label for="id-kind">Statut</label>
                    <select id="id-kind" name="kind">
                        @unless (isset(Enseignement::TYPES[$ecole->kind]))
                            <option value="">Non indiqué</option>
                        @endunless
                        @foreach (Enseignement::TYPES as $cle => $libelle)
                            <option value="{{ $cle }}" @selected($saisi('kind', $ecole->kind) === $cle)>{{ $libelle }}</option>
                        @endforeach
                    </select>
                    <x-erreur champ="kind" viser/>
                    <label for="id-year">Année de fondation</label>
                    <input id="id-year" type="text" inputmode="numeric" name="founded_year" value="{{ $saisi('founded_year', $ecole->founded_year) }}">
                    <x-erreur champ="founded_year" viser/>
                    <label for="id-web">Site web</label>
                    <input id="id-web" type="url" name="website_url" autocorrect="off" autocapitalize="none" spellcheck="false" placeholder="https://…" value="{{ $saisi('website_url', $ecole->website_url) }}">
                    <x-erreur champ="website_url" viser/>
                    <label for="id-fb">Page Facebook</label>
                    <input id="id-fb" type="url" name="facebook_url" autocorrect="off" autocapitalize="none" spellcheck="false" placeholder="https://facebook.com/…" value="{{ $saisi('facebook_url', $ecole->facebook_url) }}">
                    <x-erreur champ="facebook_url" viser/>
                    <input type="hidden" name="facebook_public" value="0">
                    <label><input type="checkbox" name="facebook_public" value="1" @checked($saisi('facebook_public', $ecole->facebook_public))> Afficher le lien Facebook sur la page publique</label>
                </fieldset>
            @endif
            @include('rubriques.source')
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @elseif ($rubrique === 'localisation')
        <form method="post" action="{{ $lienEnregistrer('localisation') }}" aria-labelledby="formulaire-rubrique" @if ($repris) data-non-envoye @endif>
            @csrf
            <label for="loc-city">Ville <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
            <input id="loc-city" type="text" name="city" maxlength="120" required value="{{ $saisi('city', $site->city) }}">
            <x-erreur champ="city" viser/>
            <label for="loc-district">Arrondissement</label>
            <input id="loc-district" type="text" name="district" maxlength="120" value="{{ $saisi('district', $site->district) }}">
            <x-erreur champ="district" viser/>
            <label for="loc-neighbourhood">Quartier</label>
            <input id="loc-neighbourhood" type="text" name="neighbourhood" maxlength="120" value="{{ $saisi('neighbourhood', $site->neighbourhood) }}">
            <x-erreur champ="neighbourhood" viser/>
            <label for="loc-landmark">Repère pour trouver l’entrée</label>
            <span class="champ-aide">Ex. : 200 m après le rond-point Tié-Tié, face à la pharmacie.</span>
            <input id="loc-landmark" type="text" name="landmark" maxlength="250" value="{{ $saisi('landmark', $site->landmark) }}">
            <x-erreur champ="landmark" viser/>
            <fieldset class="mt-4">
                <legend>Coordonnées GPS</legend>
                <label for="loc-lat">Latitude (-6 à 5)</label>
                <input id="loc-lat" type="text" inputmode="decimal" name="latitude" value="{{ $saisi('latitude', $site->latitude) }}">
                <x-erreur champ="latitude" viser/>
                <label for="loc-lon">Longitude (10 à 20)</label>
                <input id="loc-lon" type="text" inputmode="decimal" name="longitude" value="{{ $saisi('longitude', $site->longitude) }}">
                <x-erreur champ="longitude" viser/>
                @if (! $mandat)
                    <label for="loc-source">Origine de la position</label>
                    <select id="loc-source" name="position_source">
                        @foreach (ContenuRubrique::SOURCES_POSITION as $clePos => $libPos)
                            <option value="{{ $clePos }}" @selected($saisi('position_source', $site->position_source ?? 'carte_en_ligne') === $clePos)>{{ $libPos }}</option>
                        @endforeach
                    </select>
                    <x-erreur champ="position_source" viser/>
                @endif
            </fieldset>
            @include('rubriques.source')
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @elseif ($rubrique === 'enseignement')
        @if ($mandat && $horairesEnCours)
            <x-ui.message>Ancienne proposition d’horaires en cours : {{ PageProposal::libelle($horairesEnCours->shifts) }} · {{ $horairesEnCours->etat((bool) $mandat) }}.</x-ui.message>
        @endif
        <form method="post" action="{{ $lienEnregistrer('enseignement') }}" aria-labelledby="formulaire-rubrique" @if ($repris) data-non-envoye @endif>
            @csrf
            <fieldset class="mt-4">
                <legend>Niveaux enseignés sur ce site <abbr class="pp-requis" title="Obligatoire">*</abbr></legend>
                <x-erreur champ="cycles" viser/>
                <div class="jours">
                    @foreach (Enseignement::CYCLES as $cle => $libelle)
                        <label><input type="checkbox" name="cycles[]" value="{{ $cle }}" @checked(in_array($cle, $coches('cycles', $cyclesActifs), true))> {{ $libelle }}</label>
                    @endforeach
                </div>
            </fieldset>
            <fieldset class="mt-4">
                <legend>Langues d’enseignement</legend>
                <x-erreur champ="teaching_languages" viser/>
                <div class="jours">
                    @foreach (ContenuRubrique::LANGUES as $cle => $libelle)
                        <label><input type="checkbox" name="teaching_languages[]" value="{{ $cle }}" @checked(in_array($cle, $coches('teaching_languages', $languesActives), true))> {{ $libelle }}</label>
                    @endforeach
                </div>
            </fieldset>
            <fieldset class="mt-4">
                <legend>Horaires</legend>
                <x-erreur champ="shifts" viser/>
                <div class="jours">
                    @foreach (PageProposal::HORAIRES as $cle => $libelle)
                        <label><input type="checkbox" name="shifts[]" value="{{ $cle }}" @checked(in_array($cle, $coches('shifts', $horairesActifs), true))> {{ $libelle }}</label>
                    @endforeach
                </div>
            </fieldset>
            <label for="ens-note">Précision sur le programme</label>
            <textarea id="ens-note" name="curriculum_note" rows="3" maxlength="300" placeholder="300 caractères maximum">{{ $saisi('curriculum_note', $site->curriculum_note) }}</textarea>
            <x-erreur champ="curriculum_note" viser/>
            <label for="ens-date">Date de déclaration <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
            <input id="ens-date" type="date" name="declared_on" value="{{ $saisi('declared_on', $jour) }}" max="{{ $jour }}" required>
            <x-erreur champ="declared_on" viser/>
            @include('rubriques.source')
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @elseif ($rubrique === 'equipements')
        <form method="post" action="{{ $lienEnregistrer('equipements') }}" aria-labelledby="formulaire-rubrique" @if ($repris) data-non-envoye @endif>
            @csrf
            <p class="indication">« Ne pas modifier » laisse l’équipement tel qu’il est sur la page. « Ne plus afficher » l’enlève de la page.</p>
            <x-erreur champ="equipements" viser/>
            @php
                $demandes = collect($attente['facts'] ?? [])->concat(array_map(fn (array $fait): array => ['value' => ContenuRubrique::NE_PLUS_AFFICHER] + $fait, $attente['retires'] ?? []))
                    ->keyBy(ContenuRubrique::cleEquipement(...));
            @endphp
            @foreach (ContenuRubrique::equipementsDuSite($site) as $cle => ['libelle' => $libelle, 'actuel' => $actuel])
                @php
                    $champ = 'equipements.'.$cle;
                    $noteEnLigne = $actuel['note'] ?? null;
                    // Déjà dans la demande qui attend : « Ne pas modifier » voudrait dire deux choses.
                    $demande = $demandes->get($cle);
                    $note = $saisi($champ.'.note', $demande ? $demande['note'] ?? null : $noteEnLigne);
                @endphp
                <label for="eq-{{ $cle }}-val">{{ $libelle }}
                    <span class="champ-aide">{{ $actuel ? 'Sur la page : '.implode(' · ', array_filter([ElementRubrique::etatEquipement($actuel), $noteEnLigne])) : 'Pas sur la page' }}</span>
                </label>
                <select id="eq-{{ $cle }}-val" name="equipements[{{ $cle }}][value]">
                    @if (! $demande || $reprise)<option value="">Ne pas modifier</option>@endif
                    @foreach (ContenuRubrique::ETATS_EQUIPEMENT + ($actuel ? [ContenuRubrique::NE_PLUS_AFFICHER => 'Ne plus afficher'] : []) as $v => $l)
                        <option value="{{ $v }}" @selected($saisi($champ.'.value', $demande['value'] ?? null) === $v)>{{ $l }}</option>
                    @endforeach
                </select>
                <x-erreur :champ="$champ.'.value'" viser/>
                <details @if ($note !== $noteEnLigne || $errors->has($champ.'.note')) open @endif>
                    <summary>{{ filled($noteEnLigne) ? 'Changer la précision' : 'Ajouter une précision' }}</summary>
                    <label for="eq-{{ $cle }}-note">Précision sur « {{ $libelle }} »</label>
                    <input id="eq-{{ $cle }}-note" type="text" name="equipements[{{ $cle }}][note]" maxlength="120" value="{{ $note }}">
                    <x-erreur :champ="$champ.'.note'" viser/>
                </details>
            @endforeach
            <label for="eq-date">Date de déclaration <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
            <input id="eq-date" type="date" name="observed_on" value="{{ $saisi('observed_on', $jour) }}" max="{{ $jour }}" required>
            <x-erreur champ="observed_on" viser/>
            @include('rubriques.source')
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @elseif ($rubrique === 'places_effectifs')
        <form method="post" action="{{ $lienEnregistrer('places_effectifs') }}" aria-labelledby="formulaire-rubrique" @if ($repris) data-non-envoye @endif>
            @csrf
            {{-- Premier bouton du formulaire : la touche Entrée envoie la demande au lieu d'ajouter une ligne. --}}
            <button type="submit" hidden></button>
            @foreach ([
                'openings' => ['Disponibilité des places', 'Afficher les disponibilités de places sur la page publique', 'state', 'État des places', ContenuRubrique::ETATS_PLACES, 'Ex. CM2'],
                'class_sizes' => ['Effectifs par classe', 'Afficher les tranches d’effectifs sur la page publique', 'band', 'Tranche d’effectif', ContenuRubrique::TRANCHES_EFFECTIFS, 'Ex. 6e'],
            ] as $liste => [$legende, $montrer, $etat, $nomEtat, $etats, $exemple])
                @php
                    $lignes = $repris
                        ? array_map(fn (mixed $l): array => array_filter((array) $l, fn (mixed $v): bool => is_scalar($v) && filled($v)), array_values((array) old($liste)))
                        : ($attente[$liste] ?? $site->$liste ?? []);
                    if ($lignes === [] || ($repris && old('ajouter') === $liste)) {
                        $lignes[] = [];
                    }
                @endphp
                <fieldset class="mt-4">
                    <legend>{{ $legende }}</legend>
                    {{-- Une première annonce est écrite pour être lue : la case part cochée. --}}
                    <label><input type="checkbox" name="show_{{ $liste }}_public" value="1" @checked($saisi('show_'.$liste.'_public', ! $site->$liste || $site->{'show_'.$liste.'_public'}))> {{ $montrer }}</label>
                    <x-erreur :champ="$liste" viser/>
                    @if ($cyclesActifs === [])
                        <p class="indication">Les cycles de ce site se choisissent d’abord dans « Cycles, langues et horaires ».</p>
                    @else
                        <p class="champ-aide">Sans cette case, les familles ne voient pas ces lignes.</p>
                        @foreach ($lignes as $rang => $ligne)
                            @php
                                $nom = $liste.'['.$rang.']';
                                $id = $liste.'-'.$rang;
                                $champ = $liste.'.'.$rang;
                                $passee = $liste === 'openings' && filled($ligne['expires_on'] ?? null) && $ligne['expires_on'] < $jour;
                            @endphp
                            <fieldset class="dossier" @if ($ligne === [] && $loop->last) id="ajout-{{ $liste }}" @endif>
                                <legend>{{ implode(' · ', array_filter([Enseignement::CYCLES[$ligne['cycle'] ?? ''] ?? null, $ligne['level_label'] ?? null])) ?: 'Nouvelle ligne' }}</legend>
                                @if ($ligne === [])
                                    <p class="champ-aide">Rien à annoncer ? Cette ligne peut rester vide.</p>
                                @endif
                                <label for="{{ $id }}-cycle">Cycle <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
                                <select id="{{ $id }}-cycle" name="{{ $nom }}[cycle]">
                                    <option value="">Choisir</option>
                                    @foreach ($cyclesActifs as $c)
                                        <option value="{{ $c }}" @selected(($ligne['cycle'] ?? null) === $c)>{{ Enseignement::CYCLES[$c] ?? $c }}</option>
                                    @endforeach
                                </select>
                                <x-erreur :champ="$champ.'.cycle'" viser/>
                                <label for="{{ $id }}-classe">Classe ou niveau</label>
                                <input id="{{ $id }}-classe" type="text" name="{{ $nom }}[level_label]" maxlength="80" placeholder="{{ $exemple }}" value="{{ $ligne['level_label'] ?? '' }}">
                                <x-erreur :champ="$champ.'.level_label'" viser/>
                                <label for="{{ $id }}-etat">{{ $nomEtat }} <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
                                <select id="{{ $id }}-etat" name="{{ $nom }}[{{ $etat }}]">
                                    <option value="">Choisir</option>
                                    @foreach ($etats as $k => $l)
                                        <option value="{{ $k }}" @selected(($ligne[$etat] ?? null) === $k)>{{ $l }}</option>
                                    @endforeach
                                </select>
                                <x-erreur :champ="$champ.'.'.$etat" viser/>
                                <label for="{{ $id }}-precision">Précision</label>
                                <input id="{{ $id }}-precision" type="text" name="{{ $nom }}[detail]" maxlength="160" value="{{ $ligne['detail'] ?? '' }}">
                                <x-erreur :champ="$champ.'.detail'" viser/>
                                @if ($liste === 'openings')
                                    <label for="{{ $id }}-expire">Valable jusqu’au <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
                                    @if ($passee)
                                        <span class="champ-aide">Date passée : les familles ne voient plus cette annonce.</span>
                                    @endif
                                    <input id="{{ $id }}-expire" type="date" name="{{ $nom }}[expires_on]" value="{{ $ligne['expires_on'] ?? '' }}" @unless ($passee) min="{{ $jour }}" @endunless>
                                    <x-erreur :champ="$champ.'.expires_on'" viser/>
                                @endif
                                @if ($ligne !== [])
                                    <label><input type="checkbox" name="{{ $nom }}[retirer]" value="1" @checked($ligne['retirer'] ?? false)> Retirer cette ligne</label>
                                @endif
                            </fieldset>
                        @endforeach
                        <button type="submit" class="secondaire" name="ajouter" value="{{ $liste }}" formnovalidate>Ajouter une ligne</button>
                    @endif
                </fieldset>
            @endforeach
            @include('rubriques.source')
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @elseif ($rubrique === 'mot_direction')
        @if ($autresSitesCommuns->isNotEmpty())
            <p class="indication"><strong>Portée commune :</strong> cette modification concerne aussi {{ $autresSitesCommuns->map(fn ($s) => $s->nomEtVille($autresSitesCommuns))->implode(' ; ') }}.</p>
        @endif
        <x-mot-retire :site="$site" :ecole="(bool) $mandat"/>
        <form method="post" action="{{ $lienEnregistrer('mot_direction') }}" aria-labelledby="formulaire-rubrique" @if ($repris) data-non-envoye @endif>
            @csrf
            <label for="mot-corps">Mot de la direction <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
            <textarea id="mot-corps" name="statement_body" rows="5" maxlength="600" placeholder="600 caractères maximum" required>{{ $saisi('statement_body', $site->statement_body) }}</textarea>
            <x-erreur champ="statement_body" viser/>
            <label for="mot-date">Date de déclaration <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
            <span class="champ-aide">
                Date à laquelle la direction formule ce texte (affichée sur la page publique).
                @if ($site->statement_stated_on) Texte actuellement publié : déclaré le {{ Enseignement::date($site->statement_stated_on) }}. @endif
            </span>
            <input id="mot-date" type="date" name="statement_stated_on" value="{{ $saisi('statement_stated_on') }}" max="{{ $jour }}" required>
            <x-erreur champ="statement_stated_on" viser/>
            @include('rubriques.source')
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @elseif ($ecranLogo)
        @include('rubriques.envoi-logo', ['action' => $lienEnregistrer('photos'), 'retour' => AdressesEcole::rubrique($site, 'photos', $mandat), 'autresSites' => $autresSitesCommuns])
    @elseif ($rubrique === 'photos')
        @if ($mandat)
            @include('rubriques.envoi-photos', ['action' => $lienEnregistrer('photos'), 'retour' => AdressesEcole::rubrique($site, 'photos', $mandat)])
        @endif
        <form method="post" enctype="multipart/form-data" action="{{ $lienEnregistrer('photos') }}" aria-labelledby="formulaire-rubrique" @if ($mandat) data-envoi-simple @endif @if ($repris) data-non-envoye @endif>
            @csrf
            <label for="ph-kind">Emplacement <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
            <select id="ph-kind" name="kind" required>
                <option value="">Choisir</option>
                @foreach (ContenuRubrique::GENRES_MEDIA as $cle => $libelle)
                    @if ($cle !== 'logo' || $peutCommun)
                        <option value="{{ $cle }}" @selected($saisi('kind') === $cle)>{{ $libelle }}</option>
                    @endif
                @endforeach
            </select>
            <x-erreur champ="kind" viser/>
            <label for="ph-subject">Sujet de la vue</label>
            <select id="ph-subject" name="subject">
                <option value="">Choisir</option>
                @foreach (ContenuRubrique::SUJETS_MEDIA as $cle => $libelle)
                    <option value="{{ $cle }}" @selected($saisi('subject') === $cle)>{{ $libelle }}</option>
                @endforeach
            </select>
            <x-erreur champ="subject" viser/>
            @php
                ['format' => $format, 'poids' => $poids] = ContenuRubrique::refusPhoto();
            @endphp
            <label for="ph-file">Image <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
            <span class="champ-aide">JPEG, PNG ou WebP · {{ ContenuRubrique::photoMo() }} Mo max.</span>
            @if ($repris && ! $errors->has('fichier'))
                <span class="champ-aide">Photo à choisir de nouveau : elle n’est pas gardée après un refus.</span>
            @endif
            <input id="ph-file" type="file" name="fichier" accept="{{ implode(',', ContenuRubrique::FORMATS_PHOTO) }}" required
                aria-describedby="ph-file-refus" data-format="{{ $format }}" data-poids="{{ $poids }}" data-octets="{{ ContenuRubrique::photoMo() * 1024 ** 2 }}">
            <p class="erreur" id="ph-file-refus" role="alert" @if ($errors->has('fichier')) tabindex="-1" autofocus @else hidden @endif>{{ $errors->first('fichier') }}</p>
            @vite('resources/js/photo.js')
            <label for="ph-caption">Légende</label>
            <input id="ph-caption" type="text" name="caption" maxlength="160" value="{{ $saisi('caption') }}">
            <x-erreur champ="caption" viser/>
            <label for="ph-alt">Description alternative</label>
            <input id="ph-alt" type="text" name="alt_text" maxlength="160" value="{{ $saisi('alt_text') }}">
            <x-erreur champ="alt_text" viser/>
            @if ($mandat)
                <label for="ph-source">Origine de l’image (privé)</label>
                <input id="ph-source" type="text" name="source" maxlength="200" value="{{ $saisi('source') }}">
                <x-erreur champ="source" viser/>
            @else
                <label for="ph-droit">Pourquoi cette photo peut paraître <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
                <select id="ph-droit" name="droit" required aria-describedby="ph-droit-aide">
                    <option value="">Choisir</option>
                    @foreach (ContenuRubrique::DROITS_PHOTO as $cle => $libelle)
                        <option value="{{ $cle }}" @selected($saisi('droit') === $cle)>{{ $libelle }}</option>
                    @endforeach
                </select>
                <span class="champ-aide" id="ph-droit-aide">Jamais une image prise sur Google Maps, Facebook ou un moteur de recherche.</span>
                <x-erreur champ="droit" viser/>
                <label for="ph-source">D’où elle vient (privé) <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
                <input id="ph-source" type="text" name="source" maxlength="200" value="{{ $saisi('source') }}" required placeholder="Envoyée par le directeur le 20 décembre">
                <x-erreur champ="source" viser/>
            @endif
            <label>
                <input type="checkbox" name="controle_personnes" value="1" required>
                Sans enfant ni personne reconnaissable, et autorisée à la publication. <abbr class="pp-requis" title="Obligatoire">*</abbr>
            </label>
            <x-erreur champ="controle_personnes" viser/>
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @elseif ($rubrique === 'admissions')
        <form method="post" action="{{ $lienEnregistrer('admissions') }}" aria-labelledby="formulaire-rubrique" @if ($repris) data-non-envoye @endif>
            @csrf
            @if ($dossierModifie)
                <input type="hidden" name="target_key" value="{{ $dossierModifie['school_year'] }}">
                <p><a class="lien-compte" href="{{ AdressesEcole::rubrique($site, 'admissions', $mandat) }}#formulaire-rubrique">Ajouter plutôt une autre année</a></p>
            @endif
            @php
                $etapes = collect($dossierDepart['steps'] ?? []);
            @endphp
            <label for="adm-year">Année scolaire <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
            <input id="adm-year" type="text" name="school_year" required maxlength="30" placeholder="Ex. 2026-2027" value="{{ $saisi('school_year', $dossierDepart['school_year'] ?? null) }}">
            <x-erreur champ="school_year" viser/>
            <label for="adm-where">Où déposer le dossier</label>
            <input id="adm-where" type="text" name="where_to_apply" maxlength="300" value="{{ $saisi('where_to_apply', $dossierDepart['where_to_apply'] ?? null) }}">
            <x-erreur champ="where_to_apply" viser/>
            <label><input type="checkbox" name="on_site_only" value="1" @checked($saisi('on_site_only', $dossierDepart['on_site_only'] ?? false))> Dossiers reçus sur place uniquement</label>
            <label for="adm-docs">Pièces à fournir</label>
            <span class="champ-aide">Une pièce par ligne (10 au maximum).</span>
            <textarea id="adm-docs" name="documents_text" rows="4">{{ $saisi('documents_text', implode("\n", $dossierDepart['documents'] ?? [])) }}</textarea>
            <x-erreur champ="documents_text" viser/>
            <fieldset class="mt-4">
                <legend>Calendrier</legend>
                @foreach (ContenuRubrique::ETAPES_ADMISSION as $cle => $libelle)
                    @php
                        $etape = $etapes->first(fn (array $e): bool => ($e['step'] ?? null) === $cle && blank($e['label'] ?? null));
                    @endphp
                    <p><strong>{{ $libelle }}</strong></p>
                    @foreach (['starts_on' => 'Du', 'ends_on' => 'Au'] as $borne => $mot)
                        <label>{{ $mot }} <input type="date" name="etapes[{{ $cle }}][{{ $borne }}]" value="{{ $saisi('etapes.'.$cle.'.'.$borne, $etape[$borne] ?? null) }}"></label>
                        <x-erreur :champ="'etapes.'.$cle.'.'.$borne" viser/>
                    @endforeach
                @endforeach
                {{-- Les rentrées nommées par l'école, par exemple « Rentrée de janvier ». --}}
                @foreach ($repris ? $coches('rentrees') : $etapes->filter(fn (array $e): bool => filled($e['label'] ?? null))->values() as $rang => $rentree)
                    @php
                        $champ = 'rentrees.'.$rang;
                    @endphp
                    <label>Autre rentrée <input type="text" name="rentrees[{{ $rang }}][label]" maxlength="40" value="{{ $saisi($champ.'.label', $rentree['label'] ?? null) }}"></label>
                    <x-erreur :champ="$champ.'.label'" viser/>
                    @foreach (['starts_on' => 'Du', 'ends_on' => 'Au'] as $borne => $mot)
                        <label>{{ $mot }} <input type="date" name="rentrees[{{ $rang }}][{{ $borne }}]" value="{{ $saisi($champ.'.'.$borne, $rentree[$borne] ?? null) }}"></label>
                        <x-erreur :champ="$champ.'.'.$borne" viser/>
                    @endforeach
                @endforeach
            </fieldset>
            <label for="adm-date">Date de déclaration par l’école <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
            <input id="adm-date" type="date" name="declared_on" value="{{ $saisi('declared_on', $jour) }}" max="{{ $jour }}" required>
            <x-erreur champ="declared_on" viser/>
            @include('rubriques.source')
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @elseif ($rubrique === 'agrements')
        <form method="post" action="{{ $lienEnregistrer('agrements') }}" aria-labelledby="formulaire-rubrique" @if ($repris) data-non-envoye @endif>
            @csrf
            <label for="agr-prog">Portée</label>
            <select id="agr-prog" name="program_id">
                <option value="">Tout l’établissement</option>
                @foreach ($site->programs as $formation)
                    <option value="{{ $formation->id }}" @selected($saisi('program_id') === $formation->id)>{{ $formation->title }}</option>
                @endforeach
            </select>
            <x-erreur champ="program_id" viser/>
            <label for="agr-kind">Type de référence <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
            <select id="agr-kind" name="kind" required>
                @foreach (ContenuRubrique::GENRES_AGREMENT as $cle => $libelle)
                    <option value="{{ $cle }}" @selected($saisi('kind') === $cle)>{{ $libelle }}</option>
                @endforeach
            </select>
            <x-erreur champ="kind" viser/>
            <label for="agr-custom">Précision (si « Autre référence »)</label>
            <input id="agr-custom" type="text" name="custom_kind" maxlength="80" value="{{ $saisi('custom_kind') }}">
            <x-erreur champ="custom_kind" viser/>
            <label for="agr-ref">Référence exacte du document <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
            <input id="agr-ref" type="text" name="reference" required maxlength="160" value="{{ $saisi('reference') }}">
            <x-erreur champ="reference" viser/>
            @if (! $mandat)
                <label for="agr-ev">Preuve <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
                <select id="agr-ev" name="evidence" required>
                    <option value="">Choisir</option>
                    @foreach (ContenuRubrique::PREUVES_AGREMENT as $cle => $libelle)
                        <option value="{{ $cle }}" @selected($saisi('evidence') === $cle)>{{ $libelle }}</option>
                    @endforeach
                </select>
                <x-erreur champ="evidence" viser/>
            @endif
            <label for="agr-date">Date du document</label>
            <input id="agr-date" type="date" name="issued_on" max="{{ $jour }}" value="{{ $saisi('issued_on') }}">
            <x-erreur champ="issued_on" viser/>
            <label for="agr-src">Autorité ou source <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
            <input id="agr-src" type="text" name="source_label" required maxlength="160" value="{{ $saisi('source_label') }}">
            <x-erreur champ="source_label" viser/>
            <label for="agr-url">Lien officiel</label>
            <input id="agr-url" type="url" name="source_url" autocorrect="off" autocapitalize="none" spellcheck="false" maxlength="300" placeholder="https://…" value="{{ $saisi('source_url') }}">
            <x-erreur champ="source_url" viser/>
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @elseif ($rubrique === 'actualites')
        <form method="post" action="{{ $lienEnregistrer('actualites') }}" aria-labelledby="formulaire-rubrique" @if ($repris) data-non-envoye @endif>
            @csrf
            <label for="act-kind">Genre <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
            <select id="act-kind" name="kind" required>
                @foreach (ContenuRubrique::GENRES_ACTUALITE as $cle => $libelle)
                    <option value="{{ $cle }}" @selected($saisi('kind') === $cle)>{{ $libelle }}</option>
                @endforeach
            </select>
            <x-erreur champ="kind" viser/>
            <label for="act-title">Titre <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
            <input id="act-title" type="text" name="title" required maxlength="80" value="{{ $saisi('title') }}">
            <x-erreur champ="title" viser/>
            <label for="act-body">Texte <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
            <textarea id="act-body" name="body" rows="4" required maxlength="400" placeholder="400 caractères maximum">{{ $saisi('body') }}</textarea>
            <x-erreur champ="body" viser/>
            <label for="act-date">Date de publication <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
            <input id="act-date" type="date" name="published_on" value="{{ $saisi('published_on', $jour) }}" max="{{ $jour }}" required>
            <x-erreur champ="published_on" viser/>
            @unless ($mandat)
                <label for="act-signature">Qui signe cette actualité ? <abbr class="pp-requis" title="Obligatoire">*</abbr></label>
                <select id="act-signature" name="provided_by_school" required>
                    <option value="">Choisir</option>
                    <option value="1" @selected($saisi('provided_by_school') === '1')>L’établissement : il a écrit ce texte</option>
                    <option value="0" @selected($saisi('provided_by_school') === '0')>NTanova</option>
                </select>
                <x-erreur champ="provided_by_school" viser/>
            @endunless
            @if ($site->media->isNotEmpty())
                <label for="act-media">Photo associée</label>
                <select id="act-media" name="media_code">
                    <option value="">Aucune</option>
                    @foreach ($site->media as $media)
                        <option value="{{ $media->public_code }}" @selected($saisi('media_code') === $media->public_code)>{{ $media->caption ?: $media->public_code }}</option>
                    @endforeach
                </select>
                <x-erreur champ="media_code" viser/>
                <label for="act-mcap">Légende de la photo</label>
                <input id="act-mcap" type="text" name="media_caption" maxlength="160" value="{{ $saisi('media_caption') }}">
                <x-erreur champ="media_caption" viser/>
            @endif
            @if ($mandat)
                <label>
                    <input type="checkbox" name="accord" value="1" @checked($saisi('accord')) required>
                    Je confirme l’accord de l’établissement pour publier cette actualité. <abbr class="pp-requis" title="Obligatoire">*</abbr>
                </label>
                <x-erreur champ="accord" viser/>
            @else
                <fieldset class="mt-4">
                    <legend>Accord de l’établissement (privé)</legend>
                    <label>Qui <abbr class="pp-requis" title="Obligatoire">*</abbr>
                        <select name="accord_qui" required>
                            @foreach (ContenuRubrique::FONCTIONS_ACCORD as $cle => $libelle)
                                <option value="{{ $cle }}" @selected($saisi('accord_qui') === $cle)>{{ $libelle }}</option>
                            @endforeach
                        </select>
                    </label>
                    <x-erreur champ="accord_qui" viser/>
                    <label>Canal <abbr class="pp-requis" title="Obligatoire">*</abbr>
                        <select name="accord_canal" required>
                            @foreach (ContenuRubrique::CANAUX_ACCORD as $cle => $libelle)
                                <option value="{{ $cle }}" @selected($saisi('accord_canal') === $cle)>{{ $libelle }}</option>
                            @endforeach
                        </select>
                    </label>
                    <x-erreur champ="accord_canal" viser/>
                    <label>Date d’accord <abbr class="pp-requis" title="Obligatoire">*</abbr>
                        <input type="date" name="accord_le" value="{{ $saisi('accord_le') }}" max="{{ $jour }}" required>
                    </label>
                    <x-erreur champ="accord_le" viser/>
                </fieldset>
            @endif
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @endif
    @endif
    </div>
    </div>

    <h2 id="suivi">{{ $mandat ? 'Vos demandes' : 'Suivi des propositions' }}</h2>
    @if ($horairesEnCours)
        <article class="dossier">
            <p>
                <strong>Horaires</strong> · {{ PageProposal::libelle($horairesEnCours->shifts) }}
                · <x-ui.etat ton="attente">{{ $horairesEnCours->etat((bool) $mandat) }}</x-ui.etat>
            </p>
            <p><a class="lien-compte" href="{{ $mandat ? route('horaires.fiche', [$mandat, $site]) : route('admin.relecture') }}">Ouvrir le suivi</a></p>
        </article>
    @endif
    @foreach ($propositions as $item)
        @include('rubriques.suivi', ['item' => $item, 'site' => $site])
    @endforeach
    @if ($propositions->isEmpty() && ! $horairesEnCours)
        <p>{{ $mandat ? 'Aucune demande en cours pour le moment.' : 'Aucune proposition pour le moment.' }}</p>
    @endif
    {{ $propositions->fragment('suivi')->links() }}
</x-mise-en-page>
