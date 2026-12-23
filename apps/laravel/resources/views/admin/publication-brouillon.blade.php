@use('App\Actions\Rubriques\ComparerRubrique')
@use('App\Enums\Publication')
@use('App\Models\CampusPublicationProposal')
@use('App\Support\Enseignement')
@php
    $acteur = auth()->user();
    $ouverte = $propositions->first(fn (CampusPublicationProposal $p): bool => in_array($p->status, CampusPublicationProposal::OUVERTES, true));
@endphp
<x-mise-en-page :titre="'Première publication · '.$site->institution->name">
    <p>
        <a class="lien-compte" href="{{ route('admin.catalogue.index') }}">Catalogue</a> ·
        <a href="{{ route('admin.rubriques.ma-page', $site) }}">Préparer cette page (Ma page)</a>
    </p>

    <p class="contexte">
        <strong>{{ $site->institution->name }}</strong>
        @if ($site->label) · {{ $site->label }}@endif
        · Statut actuel : <strong>{{ $site->publication->value }}</strong>
        @if ($site->public_number) · nº {{ $site->public_number }}@endif
    </p>

    @if ($diagnostic['blocage_representation'])
        <p class="erreur" role="alert">{{ $diagnostic['blocage_representation'] }}</p>
    @endif

    @if ($site->publication === Publication::Brouillon)
        <section class="dossier" aria-labelledby="titre-fiche">
            <h2 id="titre-fiche" class="mt-0">Ce que dit le brouillon</h2>
            <dl class="faits-releve">
                @foreach ($fiche as $champ => $texte)
                    <div><dt>{{ $champ }}</dt><dd>@if ($texte === null)<span class="indication">Non renseigné</span>@else{{ $texte }}@endif</dd></div>
                @endforeach
            </dl>
            @if ($formationsAConfirmer)
                <p><a href="{{ route('admin.formations.site', $site) }}">Formations vues, à confirmer avec l’école</a></p>
            @endif
        </section>
    @endif

    <section class="dossier" aria-labelledby="titre-minimum">
        <h2 id="titre-minimum" class="mt-0">Minimum publiable contrôlé</h2>
        <ul>
            <li>Identité de l’établissement ({{ $site->institution->name }} · {{ Enseignement::TYPES[$site->institution->kind] ?? $site->institution->kind }}) : <strong>{{ $diagnostic['criteres']['identite'] ? 'OK' : 'Manquant' }}</strong></li>
            <li>Localité justifiée ({{ $diagnostic['ville_candidate'] ?: 'absente' }}) : <strong>{{ $diagnostic['criteres']['localite'] ? 'OK' : 'Manquante' }}</strong></li>
            <li>Information pédagogique ou pratique utile (cycle, formation, horaire ou repère) : <strong>{{ $diagnostic['criteres']['info_utile'] ? 'OK' : 'Manquante' }}</strong></li>
            <li>Espace privé ouvert : <strong>{{ $diagnostic['criteres']['prive_ouvert'] ? 'OK' : 'Suspendu' }}</strong></li>
        </ul>
        <p class="indication">Ni GPS, ni compte école, ni téléphone, ni photo, ni tarif, ni horaire fictif ne sont obligatoires.</p>

        @if ($diagnostic['inconnus'] !== [])
            <h3>Éléments inconnus ou absents (restent masqués ou non affichés)</h3>
            <ul>
                @foreach ($diagnostic['inconnus'] as $inconnu)
                    <li>{{ $inconnu }}</li>
                @endforeach
            </ul>
        @endif

        @if ($diagnostic['ineligibles'] !== [])
            <h3>Éléments privés ou inéligibles (jamais publiés sans accord distinct)</h3>
            <ul>
                @foreach ($diagnostic['ineligibles'] as $ineligible)
                    <li>{{ $ineligible }}</li>
                @endforeach
            </ul>
        @endif

        @if ($diagnostic['rapports']->isNotEmpty())
            <h3>Sources rattachées à ce site ({{ $diagnostic['rapports']->count() }})</h3>
            <ul>
                @foreach ($diagnostic['rapports'] as $rapport)
                    <li>
                        {{ $rapport::SOURCES[$rapport->origin] ?? $rapport->origin }} · {{ $rapport->school_name }} ({{ $rapport->created_at?->timezone('Africa/Brazzaville')->format('d/m/Y') }})
                        @if ($peutLireReleves)
                            <br><a href="{{ route('admin.signalements.examiner', $rapport) }}">{{ $rapport->photos_count ? 'Revoir le relevé et ses photos' : 'Revoir ce signalement' }}</a>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @if ($site->publication === Publication::Brouillon)
        <section class="dossier" aria-labelledby="titre-geste-1">
            <h2 id="titre-geste-1" class="mt-0">1. Préparer et enregistrer la version candidate (non publique)</h2>
            <form id="preparer" method="post" action="{{ route('admin.catalogue.publier.preparer', $site) }}">
                @csrf
                <label for="pub-origin">Origine de l’information</label>
                <select id="pub-origin" name="source_origin" required>
                    @foreach (CampusPublicationProposal::ORIGINES as $cle => $libelle)
                        <option value="{{ $cle }}" @selected(old('source_origin', $site->origin === 'relais' ? 'relais' : 'fondateur') === $cle)>{{ $libelle }}</option>
                    @endforeach
                </select>

                <label for="pub-source">Source communicable (ex. relevé accepté, recherche documentée, répertoire fictif)</label>
                <input id="pub-source" type="text" name="source_label" maxlength="200" required value="{{ old('source_label', $releve['source'] ?? '') }}">

                <label for="pub-ref">Référence détaillée (privée, jamais publiée)</label>
                <input id="pub-ref" type="text" name="source_reference" maxlength="500" value="{{ old('source_reference', $releve['reference'] ?? '') }}">

                <label for="pub-date">Date d’observation ou de publication de la source (laisser vide si inconnue)</label>
                <input id="pub-date" type="date" name="source_date" max="{{ now('Africa/Brazzaville')->toDateString() }}" value="{{ old('source_date', $releve['jour'] ?? '') }}">

                <label for="pub-scope">Périmètre de diffusion vérifié</label>
                <input id="pub-scope" type="text" name="scope_note" maxlength="300" required value="{{ old('scope_note', 'Page publique du site uniquement, sans contact ni tarif non autorisé') }}">

                <label for="pub-reason">Motif de la préparation</label>
                <textarea id="pub-reason" name="reason" rows="2" maxlength="500" required>{{ old('reason', $releve ? 'Première publication d’une école vue sur place par un relais.' : '') }}</textarea>

                @if ($diagnostic['propositions_admissibles']->isNotEmpty())
                    @php
                        $selectionSoumise = old('propositions_soumises') !== null;
                        $anciennesPropositions = is_array(old('propositions')) ? old('propositions') : [];
                    @endphp
                    <input type="hidden" name="propositions_soumises" value="1">
                    <fieldset>
                        <legend>Rubriques préparées à inclure dans cette première publication</legend>
                        @foreach ($diagnostic['propositions_admissibles'] as $prop)
                            <label>
                                <input type="checkbox" name="propositions[]" value="{{ $prop->id }}" @checked($selectionSoumise ? in_array($prop->id, $anciennesPropositions, true) : true)>
                                {{ \App\Actions\Rubriques\ContenuRubrique::resume($prop) }} (révision {{ $prop->revision }})
                            </label>
                            <x-comparaison :comparaison="app(ComparerRubrique::class)->handle($prop, $site)"/>
                        @endforeach
                    </fieldset>
                @endif

                <button type="submit" @disabled(! $diagnostic['minimum_ok'])>Enregistrer la version candidate (geste 1/2)</button>
            </form>
        </section>

        @if ($ouverte)
            @php
                $memeAuteur = $ouverte->author_id === $acteur->id;
                $peutExecuterGeste2 = $memeAuteur
                    ? ($peutPublierFondateur && $diagnostic['blocage_representation'] === null)
                    : $peutDeciderEtPublier;
            @endphp
            <section class="dossier" aria-labelledby="titre-geste-2">
                <h2 id="titre-geste-2" class="mt-0">2. Décider et publier cette version exacte</h2>
                <p>
                    <strong>Version candidate :</strong> révision {{ $ouverte->revision }} (base v{{ $ouverte->base_version }}) ·
                    <strong>Origine :</strong> {{ CampusPublicationProposal::ORIGINES[$ouverte->source_origin] ?? $ouverte->source_origin }} ·
                    <strong>Source :</strong> {{ $ouverte->source_label }}
                    @if ($ouverte->source_date) · datée du {{ Enseignement::date($ouverte->source_date->toDateString()) }}@endif
                </p>
                <p><strong>Périmètre :</strong> {{ $ouverte->scope_note }}</p>
                <p><strong>Sites touchés :</strong> {{ collect($ouverte->snapshot['sites_touches'] ?? [])->map(fn ($s) => ($s['libelle'] ?? 'Site').' ('.($s['ville'] ?? '').')')->implode(', ') }}</p>

                @php
                    $snap = $ouverte->snapshot ?? [];
                    $cyclesRetenus = collect($snap['cycles_candidats'] ?? [])->map(fn ($c) => Enseignement::CYCLES[$c] ?? $c)->all();
                    $propsRetenues = $snap['propositions'] ?? [];
                    $propsExclues = $snap['propositions_exclues'] ?? [];
                    $inconnusSnap = $snap['inconnus'] ?? [];
                    $ineligiblesSnap = $snap['ineligibles'] ?? [];
                @endphp
                <h3>Contenu exact retenu dans cette version</h3>
                <ul>
                    <li><strong>Établissement :</strong> {{ $snap['nom_etablissement'] ?? $site->institution->name }}</li>
                    <li><strong>Ville :</strong> {{ $snap['ville_candidate'] ?? $site->city }}</li>
                    @if (filled($snap['repere_candidat'] ?? null))
                        <li><strong>Repère :</strong> {{ $snap['repere_candidat'] }}</li>
                    @endif
                    <li><strong>Cycles retenus :</strong> {{ $cyclesRetenus !== [] ? implode(', ', $cyclesRetenus) : 'Aucun cycle dans cette version' }}</li>
                </ul>
                @if ($propsRetenues !== [])
                    <ul>
                        @foreach ($propsRetenues as $pRet)
                            @php($prop = $diagnostic['propositions_admissibles']->first(fn ($p) => $p->id === ($pRet['id'] ?? null) && $p->revision === ($pRet['revision'] ?? null)))
                            <li>
                                {{ $pRet['resume'] ?? ($pRet['section'] ?? 'Rubrique') }} (révision {{ $pRet['revision'] ?? 1 }})
                                @if ($prop)<x-comparaison :comparaison="app(ComparerRubrique::class)->handle($prop, $site)"/>@endif
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="indication">Aucune rubrique préparée supplémentaire incluse dans cette version.</p>
                @endif

                @if ($propsExclues !== [])
                    <h3>Rubriques préparées exclues de cette version</h3>
                    <ul>
                        @foreach ($propsExclues as $pExcl)
                            <li>{{ $pExcl['resume'] ?? ($pExcl['section'] ?? 'Rubrique') }} (révision {{ $pExcl['revision'] ?? 1 }}) — non appliquée</li>
                        @endforeach
                    </ul>
                @endif

                @if ($ineligiblesSnap !== [])
                    <h3>Éléments privés ou inéligibles écartés</h3>
                    <ul>
                        @foreach ($ineligiblesSnap as $itemInel)
                            <li>{{ $itemInel }}</li>
                        @endforeach
                    </ul>
                @endif

                @if ($inconnusSnap !== [])
                    <h3>Éléments absents ou inconnus (non inventés)</h3>
                    <ul>
                        @foreach ($inconnusSnap as $itemInc)
                            <li>{{ $itemInc }}</li>
                        @endforeach
                    </ul>
                @endif

                @if ($peutExecuterGeste2)
                    <form method="post" action="{{ route('admin.catalogue.publier.decider', [$site, $ouverte]) }}">
                        @csrf
                        <input type="hidden" name="revision" value="{{ $ouverte->revision }}">
                        @if ($memeAuteur)
                            <input type="hidden" name="mode_fondateur" value="1">
                            <p class="indication">Voie D1 (fondateur spécifiquement habilité, école sans représentation vérifiée ni ambiguë).</p>
                        @endif
                        <label>
                            <input type="checkbox" name="confirmer" value="1" required>
                            Je confirme la décision de publier cette version exacte sur l’annuaire public.
                        </label>
                        <button type="submit">Décider et publier (geste 2/2)</button>
                    </form>
                @else
                    <p class="indication">
                        @if ($memeAuteur && ! $peutPublierFondateur)
                            Un administrateur ordinaire ne peut pas valider sa propre préparation : un autre décideur/publieur (ou le fondateur habilité D1 sur une école sans compte) doit confirmer le second geste.
                        @elseif ($diagnostic['blocage_representation'])
                            {{ $diagnostic['blocage_representation'] }}
                        @else
                            Vos droits actuels ne permettent pas d’exécuter le second geste de publication.
                        @endif
                    </p>
                @endif
            </section>
        @endif
    @endif

    @if ($propositions->isNotEmpty())
        <h2>Historique des préparations de première publication</h2>
        <ul>
            @foreach ($propositions as $p)
                <li>
                    Révision {{ $p->revision }} · <span class="pastille-etat {{ $p->pastille() }}">{{ $p->etat() }}</span> ·
                    {{ $p->source_label }}
                    @if ($p->founder_exception) · <em>Voie D1 fondateur</em>@endif
                    @if ($p->attendControle() && app(\App\Support\SitePublic::class)->origine())
                        <form method="post" action="{{ route('admin.catalogue.publier.constater', [$site, $p]) }}">
                            @csrf
                            <button type="submit" class="action-secondaire">Vérifier maintenant</button>
                        </form>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</x-mise-en-page>
