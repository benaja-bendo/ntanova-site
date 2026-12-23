@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Actions\Rubriques\ElementRubrique')
@use('App\Models\CampusSectionProposal')
@use('App\Models\PageProposal')
@use('App\Support\AdressesEcole')
@use('App\Support\Enseignement')
@php
    $titre = CampusSectionProposal::RUBRIQUES[$rubrique] ?? 'Information';
    $routeMaPage = AdressesEcole::maPage($site, $mandat);
    $lienEnregistrer = fn (string $cle): string => AdressesEcole::rubriqueEnregistrer($site, $cle, $mandat);
    $lienRetirer = fn (string $cle): string => AdressesEcole::rubriqueRetirer($site, $cle, $mandat);
    $boutonEnvoi = $mandat ? 'Envoyer pour vérification' : 'Envoyer en relecture';
    $ecole = $site->institution;
    $cyclesActifs = $site->cycles->pluck('cycle')->all();
    $languesActives = $site->teaching_languages ?? [];
    $horairesActifs = $site->shifts ?? [];
    $faitsParCle = collect($site->facts ?? [])->keyBy('key');
    $autresSitesCommuns = \App\Models\Campus::query()->active()
        ->where('institution_id', $site->institution_id)
        ->whereKeyNot($site->id)
        ->get(['label', 'city', 'public_number']);
@endphp
<x-mise-en-page :titre="$titre" :ecole="$site->institution">
    @if ($mandat)
        <x-contexte :mandat="$mandat"/>
    @else
        <p><a class="lien-compte" href="{{ route('admin.rubriques.index') }}">Toutes les rubriques</a></p>
    @endif
    <p class="contexte"><strong>{{ $ecole->name }}</strong>@if ($site->label) · {{ $site->label }}@endif @if ($site->public_number) · nº {{ $site->public_number }} @else · Brouillon (non publié) @endif</p>
    <p>
        <a href="{{ $routeMaPage }}">← Retour à Ma page</a> ·
        @if ($site->publication === \App\Enums\Publication::Publiee && $site->public_number)
            <a href="{{ $site->adressePublique() }}/">Voir la page publique</a> ·
        @elseif (! $mandat)
            <a href="{{ route('admin.catalogue.publier.voir', $site) }}">Préparer la première publication</a> ·
        @endif
        <a href="#suivi">{{ $mandat ? 'En cours de vérification' : 'Suivi des propositions' }}</a>
    </p>

    <nav aria-label="{{ $mandat ? 'Autres informations de Ma page' : 'Toutes les rubriques de ce site' }}">
        @foreach (CampusSectionProposal::RUBRIQUES as $cle => $libelle)
            @if ($cle === $rubrique)
                <strong>{{ $libelle }}</strong>
            @else
                <a href="{{ AdressesEcole::rubrique($site, $cle, $mandat) }}">{{ $libelle }}</a>
            @endif
            @unless($loop->last) · @endunless
        @endforeach
    </nav>

    <h2>Actuellement publié</h2>
    @if ($rubrique === 'identite')
        <article class="dossier">
            <p><strong>Établissement :</strong> {{ $ecole->name }}@if ($ecole->acronym) ({{ $ecole->acronym }})@endif · {{ Enseignement::TYPES[$ecole->kind] ?? $ecole->kind }}</p>
            @if ($site->label)<p><strong>Libellé de ce site :</strong> {{ $site->label }}</p>@endif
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
            <p><strong>Cycles :</strong> {{ $cyclesActifs !== [] ? implode(', ', array_map(fn ($c) => Enseignement::CYCLES[$c] ?? $c, $cyclesActifs)) : 'Aucun' }}</p>
            <p><strong>Langues :</strong> {{ $languesActives !== [] ? implode(', ', array_map(fn ($l) => ContenuRubrique::LANGUES[$l] ?? $l, $languesActives)) : 'Non renseignées' }}</p>
            <p><strong>Horaires :</strong> {{ $horairesActifs !== [] ? implode(', ', array_map(fn ($h) => PageProposal::HORAIRES[$h] ?? $h, $horairesActifs)) : 'Non renseignés' }}</p>
            @if ($site->curriculum_note)<p><strong>Précision :</strong> {{ $site->curriculum_note }}</p>@endif
        </article>
    @elseif ($rubrique === 'equipements')
        <article class="dossier">
            @forelse ($site->facts ?? [] as $fait)
                <p><strong>{{ $fait['label'] ?? (ContenuRubrique::EQUIPEMENTS[$fait['key'] ?? ''] ?? ($fait['key'] ?? '')) }}</strong> : {{ ElementRubrique::etatEquipement($fait) }}@if (!empty($fait['note'])) · {{ $fait['note'] }}@endif{{ isset(ElementRubrique::SOURCES[$fait['source'] ?? '']) ? ' · '.ElementRubrique::SOURCES[$fait['source']] : '' }}</p>
            @empty
                <p>Aucun équipement renseigné pour le moment.</p>
            @endforelse
        </article>
    @elseif ($rubrique === 'places_effectifs')
        <article class="dossier">
            <p><strong>Places affichées :</strong> {{ $site->show_openings_public ? 'Oui' : 'Non' }} ({{ count($site->openings ?? []) }} ligne(s))</p>
            <p><strong>Effectifs affichés :</strong> {{ $site->show_class_sizes_public ? 'Oui' : 'Non' }} ({{ count($site->class_sizes ?? []) }} ligne(s))</p>
        </article>
    @elseif ($rubrique === 'mot_direction')
        @if (filled($site->statement_body))
            <article class="dossier">
                <blockquote>{{ $site->statement_body }}</blockquote>
                <p class="indication">Déclaré le {{ Enseignement::date($site->statement_stated_on) }}</p>
                <form method="post" action="{{ $lienRetirer('mot_direction') }}">
                    @csrf
                    <input type="hidden" name="cible" value="mot">
                    <button type="submit" value="retirer">Demander le retrait</button>
                </form>
            </article>
        @else
            <p>Aucun mot de la direction publié pour le moment.</p>
        @endif
    @elseif ($rubrique === 'photos')
        @php
            $medias = $ecole->media->concat($site->media);
        @endphp
        @forelse ($medias as $media)
            @php($estMasquee = in_array($media->id, $mediasMasques ?? [], true))
            <article class="dossier">
                <p>
                    <strong>{{ ContenuRubrique::GENRES_MEDIA[$media->kind] ?? ($media->kind === 'signboard' ? 'Photo d’enseigne' : $media->kind) }}</strong>@if ($media->caption) · {{ $media->caption }}@endif
                    @if ($estMasquee)<span class="pastille-etat pastille-urgent">Masquée en public · Retrait urgent en relecture</span>@endif
                </p>
                @if (! $estMasquee)
                    <p><img src="{{ route('annuaire.media', [$site->public_number, $media->public_code, 'apercu']) }}" alt="{{ $media->alt_text ?: ($media->caption ?: 'Photo') }}" width="220"></p>
                @endif
                @if (! $estMasquee && ($media->kind !== 'logo' || $peutLogo))
                    <form method="post" action="{{ $lienRetirer('photos') }}">
                        @csrf
                        <input type="hidden" name="cible" value="{{ $media->id }}">
                        <button type="submit" value="retirer">Demander le retrait</button>
                    </form>
                @endif
            </article>
        @empty
            <p>Aucune photo ou logo publié sur ce site.</p>
        @endforelse
    @elseif ($rubrique === 'admissions')
        @forelse ($site->admissions ?? [] as $dossier)
            <article class="dossier">
                <h3 class="mt-0">{{ $dossier['school_year'] ?? '' }}</h3>
                @if (!empty($dossier['where_to_apply']))<p>{{ $dossier['where_to_apply'] }}</p>@endif
                @if ($dossier['on_site_only'] ?? false)<p>Dépôt sur place uniquement.</p>@endif
                <p>Déclarée le {{ Enseignement::date($dossier['declared_on'] ?? null) }}</p>
                <form method="post" action="{{ $lienRetirer('admissions') }}">
                    @csrf
                    <input type="hidden" name="cible" value="{{ $dossier['school_year'] ?? '' }}">
                    <button type="submit" value="retirer">Demander le retrait</button>
                </form>
            </article>
        @empty
            <p>Aucune admission publiée pour le moment.</p>
        @endforelse
    @elseif ($rubrique === 'agrements')
        @forelse ($site->accreditations ?? [] as $acte)
            <article class="dossier">
                <p><strong>{{ ($acte['custom_kind'] ?? null) ?: (ContenuRubrique::GENRES_AGREMENT[$acte['kind'] ?? ''] ?? 'Référence') }}</strong> · {{ $acte['reference'] ?? '' }}</p>
                <p>{{ $acte['source_label'] ?? '' }}@if (!empty($acte['issued_on'])) · {{ Enseignement::date($acte['issued_on']) }}@endif</p>
                <form method="post" action="{{ $lienRetirer('agrements') }}">
                    @csrf
                    <input type="hidden" name="cible" value="{{ ContenuRubrique::cleAgrement($acte) }}">
                    <button type="submit" value="retirer">Demander le retrait</button>
                </form>
            </article>
        @empty
            <p>Aucune référence administrative publiée pour le moment.</p>
        @endforelse
    @elseif ($rubrique === 'actualites')
        @forelse ($site->posts ?? [] as $article)
            <article class="dossier">
                <h3 class="mt-0">{{ $article['title'] ?? '' }}</h3>
                <p>{{ $article['body'] ?? '' }}</p>
                <p>Publiée le {{ Enseignement::date($article['published_on'] ?? null) }}</p>
                <form method="post" action="{{ $lienRetirer('actualites') }}">
                    @csrf
                    <input type="hidden" name="cible" value="{{ ContenuRubrique::cleActualite($article) }}">
                    <button type="submit" value="retirer">Demander le retrait</button>
                </form>
            </article>
        @empty
            <p>Aucune actualité publiée pour le moment.</p>
        @endforelse
    @endif

    <h2 id="formulaire-rubrique">{{ $mandat ? 'Ajouter ou mettre à jour' : 'Proposer un ajout ou une mise à jour' }}</h2>
    @if ($rubrique === 'identite')
        <form method="post" action="{{ $lienEnregistrer('identite') }}" aria-labelledby="formulaire-rubrique">
            @csrf
            <label for="id-label">Libellé de ce site (ex. Campus Centre)</label>
            <input id="id-label" type="text" name="label" maxlength="120" value="{{ $site->label }}">
            @if ($peutLogo)
                <fieldset>
                    <legend>Informations communes à tout l’établissement</legend>
                    @if ($autresSitesCommuns->isNotEmpty())
                        <p class="indication"><strong>Sites également affectés :</strong> {{ $autresSitesCommuns->map(fn ($s) => $s->displayName().' ('.$s->city.')')->implode(', ') }}.</p>
                    @endif
                    <label for="id-name">Nom officiel</label>
                    <input id="id-name" type="text" name="name" maxlength="160" value="{{ $ecole->name }}" required>
                    <label for="id-acronym">Sigle (facultatif)</label>
                    <input id="id-acronym" type="text" name="acronym" maxlength="24" value="{{ $ecole->acronym }}">
                    <label for="id-kind">Statut</label>
                    <select id="id-kind" name="kind">
                        @foreach (Enseignement::TYPES as $cle => $libelle)
                            <option value="{{ $cle }}" @selected($ecole->kind === $cle)>{{ $libelle }}</option>
                        @endforeach
                    </select>
                    <label for="id-year">Année de fondation (facultative)</label>
                    <input id="id-year" type="text" inputmode="numeric" name="founded_year" value="{{ $ecole->founded_year }}">
                    <label for="id-web">Site web (facultatif)</label>
                    <input id="id-web" type="url" name="website_url" autocorrect="off" autocapitalize="none" spellcheck="false" value="{{ $ecole->website_url }}">
                    <label for="id-fb">Page Facebook https:// (facultative)</label>
                    <input id="id-fb" type="url" name="facebook_url" autocorrect="off" autocapitalize="none" spellcheck="false" value="{{ $ecole->facebook_url }}">
                    <label><input type="checkbox" name="facebook_public" value="1" @checked($ecole->facebook_public)> Afficher le lien Facebook sur la page publique</label>
                </fieldset>
            @endif
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @elseif ($rubrique === 'localisation')
        <form method="post" action="{{ $lienEnregistrer('localisation') }}" aria-labelledby="formulaire-rubrique">
            @csrf
            <label for="loc-city">Ville</label>
            <input id="loc-city" type="text" name="city" maxlength="120" required value="{{ $site->city }}">
            <label for="loc-district">Arrondissement (facultatif)</label>
            <input id="loc-district" type="text" name="district" maxlength="120" value="{{ $site->district }}">
            <label for="loc-neighbourhood">Quartier (facultatif)</label>
            <input id="loc-neighbourhood" type="text" name="neighbourhood" maxlength="120" value="{{ $site->neighbourhood }}">
            <label for="loc-landmark">Repère écrit pour trouver l’entrée</label>
            <span class="champ-aide">Ex. : 200 m après le rond-point Tié-Tié, face à la pharmacie.</span>
            <input id="loc-landmark" type="text" name="landmark" maxlength="250" value="{{ $site->landmark }}">
            <fieldset>
                <legend>Coordonnées GPS (facultatives, République du Congo)</legend>
                <label for="loc-lat">Latitude (-6 à 5)</label>
                <input id="loc-lat" type="text" inputmode="decimal" name="latitude" value="{{ $site->latitude }}">
                <label for="loc-lon">Longitude (10 à 20)</label>
                <input id="loc-lon" type="text" inputmode="decimal" name="longitude" value="{{ $site->longitude }}">
                @if (! $mandat)
                    <label for="loc-source">Origine de la position</label>
                    <select id="loc-source" name="position_source">
                        @foreach (ContenuRubrique::SOURCES_POSITION as $clePos => $libPos)
                            <option value="{{ $clePos }}" @selected(($site->position_source ?? 'carte_en_ligne') === $clePos)>{{ $libPos }}</option>
                        @endforeach
                    </select>
                @endif
            </fieldset>
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @elseif ($rubrique === 'enseignement')
        <form method="post" action="{{ $lienEnregistrer('enseignement') }}" aria-labelledby="formulaire-rubrique">
            @csrf
            <fieldset>
                <legend>Cycles et niveaux enseignés sur ce site</legend>
                <div class="cases-grille">
                    @foreach (Enseignement::CYCLES as $cle => $libelle)
                        <label><input type="checkbox" name="cycles[]" value="{{ $cle }}" @checked(in_array($cle, $cyclesActifs, true))> {{ $libelle }}</label>
                    @endforeach
                </div>
            </fieldset>
            <fieldset>
                <legend>Langues d’enseignement</legend>
                <div class="cases-grille">
                    @foreach (ContenuRubrique::LANGUES as $cle => $libelle)
                        <label><input type="checkbox" name="teaching_languages[]" value="{{ $cle }}" @checked(in_array($cle, $languesActives, true))> {{ $libelle }}</label>
                    @endforeach
                </div>
            </fieldset>
            @if ($mandat)
                <fieldset>
                    <legend>Horaires</legend>
                    <p>Aujourd’hui : {{ PageProposal::libelle($horairesActifs) }}</p>
                    @if ($horairesEnCours)
                        <p>Proposés : {{ PageProposal::libelle($horairesEnCours->shifts) }} · {{ $horairesEnCours->etat((bool) $mandat) }}</p>
                    @endif
                    <p><a class="action-secondaire" href="{{ route('horaires.fiche', [$mandat, $site]) }}">Changer les horaires</a></p>
                </fieldset>
            @else
                <fieldset>
                    <legend>Horaires</legend>
                    <div class="cases-grille">
                        @foreach (PageProposal::HORAIRES as $cle => $libelle)
                            <label><input type="checkbox" name="shifts[]" value="{{ $cle }}" @checked(in_array($cle, $horairesActifs, true))> {{ $libelle }}</label>
                        @endforeach
                    </div>
                </fieldset>
            @endif
            <label for="ens-note">Précision sur le programme (facultative, 300 caractères max)</label>
            <textarea id="ens-note" name="curriculum_note" rows="3" maxlength="300">{{ $site->curriculum_note }}</textarea>
            <label for="ens-date">Date de déclaration</label>
            <input id="ens-date" type="date" name="declared_on" value="{{ $jour }}" max="{{ $jour }}" required>
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @elseif ($rubrique === 'equipements')
        <form method="post" action="{{ $lienEnregistrer('equipements') }}" aria-labelledby="formulaire-rubrique">
            @csrf
            @foreach (ContenuRubrique::EQUIPEMENTS as $cle => $libelle)
                @php($actuel = $faitsParCle->get($cle))
                <fieldset>
                    <legend>{{ $libelle }}</legend>
                    <label for="eq-{{ $cle }}-val">État</label>
                    <select id="eq-{{ $cle }}-val" name="equipements[{{ $cle }}][value]">
                        <option value="">Ne pas modifier</option>
                        @foreach (ContenuRubrique::ETATS_EQUIPEMENT as $v => $l)
                            <option value="{{ $v }}" @selected(($actuel['value'] ?? '') === $v)>{{ $l }}</option>
                        @endforeach
                    </select>
                    <label for="eq-{{ $cle }}-note">Précision (facultative)</label>
                    <input id="eq-{{ $cle }}-note" type="text" name="equipements[{{ $cle }}][note]" maxlength="120" value="{{ $actuel['note'] ?? '' }}">
                </fieldset>
            @endforeach
            <label for="eq-date">Date de déclaration</label>
            <input id="eq-date" type="date" name="observed_on" value="{{ $jour }}" max="{{ $jour }}" required>
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @elseif ($rubrique === 'places_effectifs')
        <form method="post" action="{{ $lienEnregistrer('places_effectifs') }}" aria-labelledby="formulaire-rubrique">
            @csrf
            <fieldset>
                <legend>Disponibilité des places</legend>
                <label><input type="checkbox" name="show_openings_public" value="1" @checked($site->show_openings_public)> Afficher les disponibilités de places sur la page publique</label>
                @if ($cyclesActifs !== [])
                    <label for="pl-cycle">Cycle</label>
                    <select id="pl-cycle" name="openings[0][cycle]">
                        <option value="">Aucun</option>
                        @foreach ($cyclesActifs as $c)
                            <option value="{{ $c }}">{{ Enseignement::CYCLES[$c] ?? $c }}</option>
                        @endforeach
                    </select>
                    <label for="pl-classe">Classe ou niveau (facultatif)</label>
                    <input id="pl-classe" type="text" name="openings[0][level_label]" maxlength="80" placeholder="Ex. CM2">
                    <label for="pl-etat">État des places</label>
                    <select id="pl-etat" name="openings[0][state]">
                        <option value="">Choisir</option>
                        @foreach (ContenuRubrique::ETATS_PLACES as $k => $l)
                            <option value="{{ $k }}">{{ $l }}</option>
                        @endforeach
                    </select>
                    <label for="pl-expire">Valable jusqu’au</label>
                    <input id="pl-expire" type="date" name="openings[0][expires_on]" min="{{ $jour }}">
                    <input type="hidden" name="openings[0][said_on]" value="{{ $jour }}">
                @else
                    <p class="indication">Renseignez d’abord les cycles de ce site dans « Cycles, langues et horaires ».</p>
                @endif
            </fieldset>
            <fieldset>
                <legend>Effectifs par classe</legend>
                <label><input type="checkbox" name="show_class_sizes_public" value="1" @checked($site->show_class_sizes_public)> Afficher les tranches d’effectifs sur la page publique</label>
                @if ($cyclesActifs !== [])
                    <label for="ef-cycle">Cycle</label>
                    <select id="ef-cycle" name="class_sizes[0][cycle]">
                        <option value="">Aucun</option>
                        @foreach ($cyclesActifs as $c)
                            <option value="{{ $c }}">{{ Enseignement::CYCLES[$c] ?? $c }}</option>
                        @endforeach
                    </select>
                    <label for="ef-classe">Classe ou niveau (facultatif)</label>
                    <input id="ef-classe" type="text" name="class_sizes[0][level_label]" maxlength="80" placeholder="Ex. 6e">
                    <label for="ef-band">Tranche d’effectif</label>
                    <select id="ef-band" name="class_sizes[0][band]">
                        <option value="">Choisir</option>
                        @foreach (ContenuRubrique::TRANCHES_EFFECTIFS as $k => $l)
                            <option value="{{ $k }}">{{ $l }}</option>
                        @endforeach
                    </select>
                    <input type="hidden" name="class_sizes[0][said_on]" value="{{ $jour }}">
                @endif
            </fieldset>
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @elseif ($rubrique === 'mot_direction')
        @if ($autresSitesCommuns->isNotEmpty())
            <p class="indication"><strong>Portée commune :</strong> cette modification concerne aussi {{ $autresSitesCommuns->map(fn ($s) => $s->displayName().' ('.$s->city.')')->implode(', ') }}.</p>
        @endif
        <form method="post" action="{{ $lienEnregistrer('mot_direction') }}" aria-labelledby="formulaire-rubrique">
            @csrf
            <label for="mot-corps">Mot de la direction (600 caractères max)</label>
            <textarea id="mot-corps" name="statement_body" rows="5" maxlength="600" required>{{ old('statement_body', $site->statement_body) }}</textarea>
            <label for="mot-date">Date de déclaration (obligatoire)</label>
            <span class="champ-aide">
                Date à laquelle la direction formule ce texte (affichée sur la page publique).
                @if ($site->statement_stated_on) Texte actuellement publié : déclaré le {{ Enseignement::date($site->statement_stated_on) }}. @endif
            </span>
            <input id="mot-date" type="date" name="statement_stated_on" value="{{ old('statement_stated_on', '') }}" max="{{ $jour }}" required>
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @elseif ($rubrique === 'photos')
        <form method="post" enctype="multipart/form-data" action="{{ $lienEnregistrer('photos') }}" aria-labelledby="formulaire-rubrique">
            @csrf
            <label for="ph-kind">Emplacement</label>
            <select id="ph-kind" name="kind" required>
                <option value="">Choisir</option>
                @foreach (ContenuRubrique::GENRES_MEDIA as $cle => $libelle)
                    @if ($cle !== 'logo' || $peutLogo)
                        <option value="{{ $cle }}" @selected(old('kind') === $cle)>{{ $libelle }}</option>
                    @endif
                @endforeach
            </select>
            <label for="ph-subject">Sujet de la vue</label>
            <select id="ph-subject" name="subject">
                @foreach (ContenuRubrique::SUJETS_MEDIA as $cle => $libelle)
                    <option value="{{ $cle }}" @selected(old('subject') === $cle)>{{ $libelle }}</option>
                @endforeach
            </select>
            @php(['format' => $format, 'poids' => $poids] = ContenuRubrique::refusPhoto())
            <label for="ph-file">Image (JPEG, PNG ou WebP, {{ ContenuRubrique::photoMo() }} Mo max)</label>
            <input id="ph-file" type="file" name="fichier" accept="{{ implode(',', ContenuRubrique::FORMATS_PHOTO) }}" required
                aria-describedby="ph-file-refus" data-format="{{ $format }}" data-poids="{{ $poids }}" data-octets="{{ ContenuRubrique::photoMo() * 1024 ** 2 }}">
            <p class="erreur" id="ph-file-refus" role="alert" @if (! $errors->has('fichier')) hidden @endif>{{ $errors->first('fichier') }}</p>
            @vite('resources/js/photo.js')
            <label for="ph-caption">Légende (facultative)</label>
            <input id="ph-caption" type="text" name="caption" maxlength="160" value="{{ old('caption') }}">
            <label for="ph-alt">Description alternative (facultative)</label>
            <input id="ph-alt" type="text" name="alt_text" maxlength="160" value="{{ old('alt_text') }}">
            <label for="ph-source">Origine de l’image (privé, facultatif)</label>
            <input id="ph-source" type="text" name="source" maxlength="200" value="{{ old('source') }}">
            <label>
                <input type="checkbox" name="controle_personnes" value="1" required>
                Sans enfant ni personne reconnaissable, et autorisée à la publication.
            </label>
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @elseif ($rubrique === 'admissions')
        <form method="post" action="{{ $lienEnregistrer('admissions') }}" aria-labelledby="formulaire-rubrique">
            @csrf
            <label for="adm-year">Année scolaire (ex. 2026-2027)</label>
            <input id="adm-year" type="text" name="school_year" required maxlength="30" placeholder="2026-2027">
            <label for="adm-where">Où déposer le dossier (facultatif)</label>
            <input id="adm-where" type="text" name="where_to_apply" maxlength="300">
            <label><input type="checkbox" name="on_site_only" value="1"> Dossiers reçus sur place uniquement</label>
            <label for="adm-docs">Pièces à fournir (une par ligne, 10 au plus)</label>
            <textarea id="adm-docs" name="documents_text" rows="4"></textarea>
            <fieldset>
                <legend>Calendrier</legend>
                @foreach (ContenuRubrique::ETAPES_ADMISSION as $cle => $libelle)
                    <p><strong>{{ $libelle }}</strong></p>
                    <label>Du <input type="date" name="etapes[{{ $cle }}][starts_on]"></label>
                    <label>Au <input type="date" name="etapes[{{ $cle }}][ends_on]"></label>
                @endforeach
            </fieldset>
            <label for="adm-date">Date de déclaration par l’école</label>
            <input id="adm-date" type="date" name="declared_on" value="{{ $jour }}" max="{{ $jour }}" required>
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @elseif ($rubrique === 'agrements')
        <form method="post" action="{{ $lienEnregistrer('agrements') }}" aria-labelledby="formulaire-rubrique">
            @csrf
            <label for="agr-prog">Portée</label>
            <select id="agr-prog" name="program_id">
                <option value="">Tout l’établissement</option>
                @foreach ($site->programs as $formation)
                    <option value="{{ $formation->id }}">{{ $formation->title }}</option>
                @endforeach
            </select>
            <label for="agr-kind">Type de référence</label>
            <select id="agr-kind" name="kind" required>
                @foreach (ContenuRubrique::GENRES_AGREMENT as $cle => $libelle)
                    <option value="{{ $cle }}">{{ $libelle }}</option>
                @endforeach
            </select>
            <label for="agr-custom">Précision si « Autre référence »</label>
            <input id="agr-custom" type="text" name="custom_kind" maxlength="80">
            <label for="agr-ref">Référence exacte du document</label>
            <input id="agr-ref" type="text" name="reference" required maxlength="160">
            @if (! $mandat)
                <label for="agr-ev">Preuve</label>
                <select id="agr-ev" name="evidence" required>
                    <option value="">Choisir</option>
                    @foreach (ContenuRubrique::PREUVES_AGREMENT as $cle => $libelle)
                        <option value="{{ $cle }}">{{ $libelle }}</option>
                    @endforeach
                </select>
            @endif
            <label for="agr-date">Date du document{{ $mandat ? ' (facultatif)' : '' }}</label>
            <input id="agr-date" type="date" name="issued_on" max="{{ $jour }}">
            <label for="agr-src">Autorité ou source</label>
            <input id="agr-src" type="text" name="source_label" required maxlength="160">
            <label for="agr-url">Lien officiel https:// (facultatif)</label>
            <input id="agr-url" type="url" name="source_url" autocorrect="off" autocapitalize="none" spellcheck="false" maxlength="300">
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @elseif ($rubrique === 'actualites')
        <form method="post" action="{{ $lienEnregistrer('actualites') }}" aria-labelledby="formulaire-rubrique">
            @csrf
            <label for="act-kind">Genre</label>
            <select id="act-kind" name="kind" required>
                @foreach (ContenuRubrique::GENRES_ACTUALITE as $cle => $libelle)
                    <option value="{{ $cle }}">{{ $libelle }}</option>
                @endforeach
            </select>
            <label for="act-title">Titre (80 caractères max)</label>
            <input id="act-title" type="text" name="title" required maxlength="80">
            <label for="act-body">Texte (400 caractères max)</label>
            <textarea id="act-body" name="body" rows="4" required maxlength="400"></textarea>
            <label for="act-date">Date de publication</label>
            <input id="act-date" type="date" name="published_on" value="{{ $jour }}" max="{{ $jour }}" required>
            @if ($site->media->isNotEmpty())
                <label for="act-media">Photo associée (facultatif)</label>
                <select id="act-media" name="media_code">
                    <option value="">Aucune</option>
                    @foreach ($site->media as $media)
                        <option value="{{ $media->public_code }}">{{ $media->caption ?: $media->public_code }}</option>
                    @endforeach
                </select>
                <label for="act-mcap">Légende de la photo (facultatif)</label>
                <input id="act-mcap" type="text" name="media_caption" maxlength="160">
            @endif
            @if ($mandat)
                <label>
                    <input type="checkbox" name="accord" value="1" required>
                    Je confirme l’accord de l’établissement pour publier cette actualité.
                </label>
            @else
                <fieldset>
                    <legend>Accord de l’établissement (privé)</legend>
                    <label>Qui
                        <select name="accord_qui" required>
                            @foreach (ContenuRubrique::FONCTIONS_ACCORD as $cle => $libelle)
                                <option value="{{ $cle }}">{{ $libelle }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Canal
                        <select name="accord_canal" required>
                            @foreach (ContenuRubrique::CANAUX_ACCORD as $cle => $libelle)
                                <option value="{{ $cle }}">{{ $libelle }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Date d’accord
                        <input type="date" name="accord_le" value="{{ old('accord_le', '') }}" max="{{ $jour }}" required>
                    </label>
                </fieldset>
            @endif
            <button type="submit">{{ $boutonEnvoi }}</button>
        </form>
    @endif

    <h2 id="suivi">{{ $mandat ? 'En cours de vérification et suivi' : 'Suivi des propositions' }}</h2>
    @if ($horairesEnCours)
        <article class="dossier">
            <p>
                <strong>Horaires</strong> · {{ PageProposal::libelle($horairesEnCours->shifts) }}
                · <span class="pastille-etat pastille-attente">{{ $horairesEnCours->etat((bool) $mandat) }}</span>
            </p>
            <p><a href="{{ $mandat ? route('horaires.fiche', [$mandat, $site]) : route('admin.relecture') }}">Ouvrir le suivi</a></p>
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
