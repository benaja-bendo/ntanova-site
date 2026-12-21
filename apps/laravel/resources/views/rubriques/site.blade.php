@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Models\CampusSectionProposal')
@php
    $titre = CampusSectionProposal::RUBRIQUES[$rubrique] ?? 'Rubrique';
    $routeSite = $mandat ? 'ecole.rubriques.site' : 'admin.rubriques.site';
    $routeEnregistrer = $mandat ? 'ecole.rubriques.enregistrer' : 'admin.rubriques.enregistrer';
    $routeRetirer = $mandat ? 'ecole.rubriques.retirer' : 'admin.rubriques.retirer';
    $prefixe = $mandat ? [$mandat, $site] : [$site];
@endphp
<x-mise-en-page :titre="$titre" :ecole="$mandat ? $site->institution : null">
    @if ($mandat)
        <x-contexte :mandat="$mandat"/>
    @else
        <p><a class="lien-compte" href="{{ route('admin.rubriques.index') }}">Toutes les rubriques</a></p>
    @endif
    <p class="contexte"><strong>{{ $site->institution->name }}</strong>@if ($site->label) · {{ $site->label }}@endif · nº {{ $site->public_number }}</p>
    <nav aria-label="Autres rubriques de ce site">
        @foreach (CampusSectionProposal::RUBRIQUES as $cle => $libelle)
            @if ($cle === $rubrique)
                <strong>{{ $libelle }}</strong>
            @else
                <a href="{{ route($routeSite, [...$prefixe, $cle]) }}">{{ $libelle }}</a>
            @endif
            @unless($loop->last) · @endunless
        @endforeach
    </nav>
    <p><a href="{{ $site->adressePublique() }}/">Voir la page publique</a> · <a href="#suivi">Suivre les propositions</a></p>

    <h2>Actuellement publié</h2>
    @if ($rubrique === 'photos')
        @php
            $medias = $site->institution->media->concat($site->media);
        @endphp
        @forelse ($medias as $media)
            <article class="dossier">
                <p><strong>{{ ContenuRubrique::GENRES_MEDIA[$media->kind] ?? ($media->kind === 'signboard' ? 'Photo d’enseigne' : $media->kind) }}</strong>@if ($media->caption) · {{ $media->caption }}@endif</p>
                <p><img src="{{ route('annuaire.media', [$site->public_number, $media->public_code, 'apercu']) }}" alt="{{ $media->alt_text ?: ($media->caption ?: 'Photo') }}" width="220"></p>
                @if ($media->kind !== 'logo' || $peutLogo)
                    <form method="post" action="{{ route($routeRetirer, [...$prefixe, 'photos']) }}">
                        @csrf
                        <input type="hidden" name="cible" value="{{ $media->id }}">
                        <button type="submit">Demander le retrait</button>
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
                <p>Déclarée le {{ $dossier['declared_on'] ?? '' }}</p>
                <form method="post" action="{{ route($routeRetirer, [...$prefixe, 'admissions']) }}">
                    @csrf
                    <input type="hidden" name="cible" value="{{ $dossier['school_year'] ?? '' }}">
                    <button type="submit">Demander le retrait</button>
                </form>
            </article>
        @empty
            <p>Aucune admission publiée pour le moment.</p>
        @endforelse
    @elseif ($rubrique === 'agrements')
        @forelse ($site->accreditations ?? [] as $acte)
            <article class="dossier">
                <p><strong>{{ ($acte['custom_kind'] ?? null) ?: (ContenuRubrique::GENRES_AGREMENT[$acte['kind'] ?? ''] ?? 'Référence') }}</strong> · {{ $acte['reference'] ?? '' }}</p>
                <p>{{ $acte['source_label'] ?? '' }}@if (!empty($acte['issued_on'])) · {{ $acte['issued_on'] }}@endif</p>
                <form method="post" action="{{ route($routeRetirer, [...$prefixe, 'agrements']) }}">
                    @csrf
                    <input type="hidden" name="cible" value="{{ ContenuRubrique::cleAgrement($acte) }}">
                    <button type="submit">Demander le retrait</button>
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
                <p>Publiée le {{ $article['published_on'] ?? '' }}</p>
                <form method="post" action="{{ route($routeRetirer, [...$prefixe, 'actualites']) }}">
                    @csrf
                    <input type="hidden" name="cible" value="{{ ContenuRubrique::cleActualite($article) }}">
                    <button type="submit">Demander le retrait</button>
                </form>
            </article>
        @empty
            <p>Aucune actualité publiée pour le moment.</p>
        @endforelse
    @endif

    <h2>Proposer un ajout ou une mise à jour</h2>
    @if ($rubrique === 'photos')
        <form method="post" enctype="multipart/form-data" action="{{ route($routeEnregistrer, [...$prefixe, 'photos']) }}">
            @csrf
            <label>Emplacement
                <select name="kind" required>
                    @foreach (ContenuRubrique::GENRES_MEDIA as $cle => $libelle)
                        @if ($cle !== 'logo' || $peutLogo)
                            <option value="{{ $cle }}">{{ $libelle }}</option>
                        @endif
                    @endforeach
                </select>
            </label>
            <label>Sujet de la vue
                <select name="subject">
                    @foreach (ContenuRubrique::SUJETS_MEDIA as $cle => $libelle)
                        <option value="{{ $cle }}">{{ $libelle }}</option>
                    @endforeach
                </select>
            </label>
            <label>Image (JPEG, PNG ou WebP, 12 Mo max)
                <input type="file" name="fichier" accept="image/jpeg,image/png,image/webp" required>
            </label>
            <label>Légende (facultative)
                <input type="text" name="caption" maxlength="160">
            </label>
            <label>Description alternative (facultative)
                <input type="text" name="alt_text" maxlength="160">
            </label>
            <label>Origine de l’image (privé, facultatif)
                <input type="text" name="source" maxlength="200">
            </label>
            <label>
                <input type="checkbox" name="controle_personnes" value="1" required>
                Sans enfant ni personne reconnaissable, et autorisée à la publication.
            </label>
            <button type="submit">Envoyer en relecture</button>
        </form>
    @elseif ($rubrique === 'admissions')
        <form method="post" action="{{ route($routeEnregistrer, [...$prefixe, 'admissions']) }}">
            @csrf
            <label>Année scolaire (ex. 2026-2027)
                <input type="text" name="school_year" required maxlength="30" placeholder="2026-2027">
            </label>
            <label>Où déposer le dossier (facultatif)
                <input type="text" name="where_to_apply" maxlength="300">
            </label>
            <label>
                <input type="checkbox" name="on_site_only" value="1">
                Dossiers reçus sur place uniquement
            </label>
            <label>Pièces à fournir (une par ligne, 10 au plus)
                <textarea name="documents_text" rows="4"></textarea>
            </label>
            <fieldset>
                <legend>Calendrier</legend>
                @foreach (ContenuRubrique::ETAPES_ADMISSION as $cle => $libelle)
                    <p><strong>{{ $libelle }}</strong></p>
                    <label>Du <input type="date" name="etapes[{{ $cle }}][starts_on]"></label>
                    <label>Au <input type="date" name="etapes[{{ $cle }}][ends_on]"></label>
                @endforeach
            </fieldset>
            <label>Date de déclaration par l’école
                <input type="date" name="declared_on" value="{{ $jour }}" max="{{ $jour }}" required>
            </label>
            <button type="submit">Envoyer en relecture</button>
        </form>
    @elseif ($rubrique === 'agrements')
        <form method="post" action="{{ route($routeEnregistrer, [...$prefixe, 'agrements']) }}">
            @csrf
            <label>Portée
                <select name="program_id">
                    <option value="">Tout l’établissement</option>
                    @foreach ($site->programs as $formation)
                        <option value="{{ $formation->id }}">{{ $formation->title }}</option>
                    @endforeach
                </select>
            </label>
            <label>Type de référence
                <select name="kind" required>
                    @foreach (ContenuRubrique::GENRES_AGREMENT as $cle => $libelle)
                        <option value="{{ $cle }}">{{ $libelle }}</option>
                    @endforeach
                </select>
            </label>
            <label>Précision si « Autre référence »
                <input type="text" name="custom_kind" maxlength="80">
            </label>
            <label>Référence exacte du document
                <input type="text" name="reference" required maxlength="160">
            </label>
            <label>Preuve
                <select name="evidence" required>
                    @foreach (ContenuRubrique::PREUVES_AGREMENT as $cle => $libelle)
                        <option value="{{ $cle }}">{{ $libelle }}</option>
                    @endforeach
                </select>
            </label>
            <label>Date du document
                <input type="date" name="issued_on" max="{{ $jour }}">
            </label>
            <label>Autorité ou source
                <input type="text" name="source_label" required maxlength="160">
            </label>
            <label>Lien officiel https:// (facultatif)
                <input type="url" name="source_url" maxlength="300">
            </label>
            <button type="submit">Envoyer en relecture</button>
        </form>
    @elseif ($rubrique === 'actualites')
        <form method="post" action="{{ route($routeEnregistrer, [...$prefixe, 'actualites']) }}">
            @csrf
            <label>Genre
                <select name="kind" required>
                    @foreach (ContenuRubrique::GENRES_ACTUALITE as $cle => $libelle)
                        <option value="{{ $cle }}">{{ $libelle }}</option>
                    @endforeach
                </select>
            </label>
            <label>Titre (80 caractères max)
                <input type="text" name="title" required maxlength="80">
            </label>
            <label>Texte (400 caractères max)
                <textarea name="body" rows="4" required maxlength="400"></textarea>
            </label>
            <label>Date de publication
                <input type="date" name="published_on" value="{{ $jour }}" max="{{ $jour }}" required>
            </label>
            @if ($site->media->isNotEmpty())
                <label>Photo associée (facultatif)
                    <select name="media_code">
                        <option value="">Aucune</option>
                        @foreach ($site->media as $media)
                            <option value="{{ $media->public_code }}">{{ $media->caption ?: $media->public_code }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Légende de la photo (facultatif)
                    <input type="text" name="media_caption" maxlength="160">
                </label>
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
                        <input type="date" name="accord_le" value="{{ $jour }}" max="{{ $jour }}" required>
                    </label>
                </fieldset>
            @endif
            <button type="submit">Envoyer en relecture</button>
        </form>
    @endif

    <h2 id="suivi">Suivi des propositions</h2>
    @forelse ($propositions as $item)
        @include('rubriques.suivi', ['item' => $item, 'site' => $site])
    @empty
        <p>Aucune proposition pour le moment.</p>
    @endforelse
    {{ $propositions->fragment('suivi')->links() }}

    @if ($mandat)
        <p><a class="lien-compte" href="{{ route('ecole.espace', $mandat) }}">Mon espace école</a></p>
    @endif
</x-mise-en-page>
