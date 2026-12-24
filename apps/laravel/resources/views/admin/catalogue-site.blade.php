@use('App\Actions\Ecoles\SimulerOperationStructurelle')
@use('App\Enums\Publication')
<x-mise-en-page :titre="'Dossier · '.$site->institution->name">
    <p>
        <a href="{{ route('admin.catalogue.index') }}">Catalogue</a>
        · <a href="{{ route('admin.historique', ['site' => $site->id]) }}">Historique de ce site</a>
        @if ($site->publication !== Publication::Retiree)
            · <a href="{{ route('admin.rubriques.ma-page', $site) }}">Préparer Ma page</a>
            · <a href="{{ route('admin.formations.site', $site) }}">Formations</a>
        @endif
        @if ($site->publication === Publication::Brouillon)
            · <a href="{{ route('admin.catalogue.publier.voir', $site) }}">Première publication</a>
        @elseif ($site->publication === Publication::Publiee && $site->public_number)
            · <a href="{{ $site->adressePublique() }}/">Page publique</a>
            @if (auth()->user()->peutEnInterne('publier'))
                · <a href="{{ route('admin.accords.site', [$site, 'frais']) }}">Accord sur les prix</a>
                · <a href="{{ route('admin.accords.site', [$site, 'telephone']) }}">Accord sur le numéro</a>
            @endif
        @endif
    </p>

    <section class="dossier">
        <h2>Identité, publication et provenance</h2>
        <p>
            <strong>{{ $site->institution->name }}</strong>
            @if ($site->label) · {{ $site->label }}@endif
            · Statut : <strong>{{ $site->publication->libelle() }}</strong>
            @if ($site->public_number) · nº {{ $site->public_number }} ({{ $site->public_slug }})@else · <em>aucun numéro public</em>@endif
        </p>
        <p>Lieu : {{ implode(' · ', array_filter([$site->city, $site->district, $site->neighbourhood, $site->landmark])) ?: 'Non renseigné' }}</p>
        <p>GPS : @if ($site->latitude !== null && $site->longitude !== null){{ $site->latitude }}, {{ $site->longitude }} ({{ \App\Actions\Rubriques\ContenuRubrique::SOURCES_POSITION[$site->position_source] ?? 'Origine non précisée' }})@else <em>Non géolocalisé (publiable hors carte)</em>@endif</p>
        <p>Origine catalogue : {{ $site->origin ?? 'non précisée' }}@if ($site->profile_source) · Source fiche : {{ $site->profile_source }}@endif @if ($site->profile_declared_on) · Déclarée le {{ $site->profile_declared_on }}@endif</p>
        @if ($distinction)<p>Créé malgré une ressemblance, raison notée : {{ $distinction }}</p>@endif
        @if (! empty($site->provenance_notes))
            <h3>Notes privées de provenance</h3>
            <ul>
                @foreach ($site->provenance_notes as $note)
                    <li>
                        {{ $note['origin'] ?? 'source' }}
                        @if (! empty($note['source_label'])) · {{ $note['source_label'] }}@endif
                        @if (! empty($note['source_reference'])) · réf. {{ $note['source_reference'] }}@endif
                        @if (! empty($note['source_date'])) · datée du {{ $note['source_date'] }}@endif
                        @if (! empty($note['saisi_le'])) (enregistrée le {{ $note['saisi_le'] }})@endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @if ($niveau)
        @include('admin.niveau-site')
    @endif

    <section class="dossier">
        <h2>Manques, échéances et suivis ouverts</h2>
        <p><strong>Recommandation avant toute relance :</strong> {{ $diagnostic['recommandation_terrain'] }}</p>
        <p class="indication">
            Suivis déjà ouverts ({{ $diagnostic['suivis_ouverts']['total'] }}) :
            {{ $diagnostic['suivis_ouverts']['propositions_rubriques'] }} rubrique(s),
            {{ $diagnostic['suivis_ouverts']['propositions_formations'] }} formation(s),
            {{ $diagnostic['suivis_ouverts']['propositions_horaires'] }} horaire(s),
            {{ $diagnostic['suivis_ouverts']['propositions_publication'] }} 1re publication(s),
            {{ $diagnostic['suivis_ouverts']['accords_en_attente'] }} accord(s),
            {{ $diagnostic['suivis_ouverts']['missions_ouvertes'] }} mission(s),
            {{ $diagnostic['suivis_ouverts']['invitations_ouvertes'] }} invitation(s),
            {{ $diagnostic['suivis_ouverts']['signalements_ouverts'] }} signalement(s).
        </p>
        @if ($diagnostic['expirations'] !== [])
            <h3>Échéances à surveiller</h3>
            <ul>
                @foreach ($diagnostic['expirations'] as $exp)
                    <li><strong>{{ $exp['libelle'] }}</strong>@if ($exp['date'] !== '') ({{ $exp['date'] }})@endif</li>
                @endforeach
            </ul>
        @endif
        @if ($diagnostic['manques'] !== [])
            <h3>Informations manquantes ou incomplètes</h3>
            <ul>
                @foreach ($diagnostic['manques'] as $manque)
                    <li><strong>{{ $manque['libelle'] }}</strong> [{{ $manque['gravite'] }}] — {{ $manque['conseil'] }}</li>
                @endforeach
            </ul>
        @else
            <p>Aucun manque majeur repéré sur cette fiche.</p>
        @endif
    </section>

    <section class="dossier">
        <h2>Signalements et relevés rattachés ({{ $signalements->count() }})</h2>
        @forelse ($signalements as $sig)
            <article>
                <p>
                    <a href="{{ route('admin.signalements.examiner', $sig) }}">{{ $sig->school_name }}</a>
                    · {{ $sig::SOURCES[$sig->origin] ?? $sig->origin }}
                    · {{ $sig::ETATS[$sig->status] ?? $sig->status }}
                    · {{ $sig->created_at?->format('d/m/Y') }}
                </p>
                @if ($peutVoirContactsPrives && $sig->relationLoaded('contacts') && $sig->contacts->isNotEmpty())
                    <p class="indication">
                        Contacts privés relevés (accès restreint administrateur/fondateur) :
                        @foreach ($sig->contacts as $contact)
                            @php($personne = $contact->details)
                            {{ $personne['nom'] ?? 'Contact' }} ({{ \App\Models\SchoolReportContact::FONCTIONS[$personne['fonction'] ?? ''] ?? 'Direction' }})@if (! empty($personne['accord']) && filled($personne['whatsapp'] ?? null)) — +{{ $personne['whatsapp'] }}@endif @if (! $loop->last) ; @endif
                        @endforeach
                    </p>
                @endif
            </article>
        @empty
            <p>Aucun signalement rattaché à ce site.</p>
        @endforelse
        @if (! $peutVoirContactsPrives)
            <p class="indication">Les contacts privés relevés sur le terrain restent masqués pour ton rôle.</p>
        @endif
    </section>

    <section class="dossier">
        <h2>Modifications, accords et missions liés</h2>
        <p>
            Rubriques : {{ $rubriques->count() }} · Formations : {{ $formations->count() }} · Horaires : {{ $horaires->count() }}
            · Accords : {{ $accords->count() }} · 1res publications : {{ $publications->count() }} · Missions : {{ $missions->count() }}
        </p>
        @if ($missions->isNotEmpty())
            <h3>Missions terrain sur ce site</h3>
            <ul>
                @foreach ($missions as $m)
                    <li>{{ $m->title }} · {{ $m->status }} · {{ $m->relais?->name ?? 'Relais' }} · {{ $m->created_at?->format('d/m/Y') }}</li>
                @endforeach
            </ul>
        @endif
    </section>

    <section class="dossier" id="simulation-structurelle">
        <h2>Simulation d’impact structurel (lecture seule, pour arbitrage fondateur)</h2>
        <p class="indication">Cette vue n’exécute aucune modification en base. Elle inventorie les numéros, alias, médias, accords, mandats, invitations, questions et risques avant tout arbitrage sur une fusion, un transfert ou une scission.</p>
        <form method="get" action="{{ route('admin.catalogue.site', $site) }}#simulation-structurelle">
            <label for="sim-op">Opération à simuler</label>
            <select id="sim-op" name="sim_operation">
                <option value="">Choisir une opération</option>
                @foreach (SimulerOperationStructurelle::OPERATIONS as $cle => $libelle)
                    <option value="{{ $cle }}" @selected($simOperation === $cle)>{{ $libelle }}</option>
                @endforeach
            </select>
            <label for="sim-q">Filtrer les établissements ou sites cibles</label>
            <input id="sim-q" type="search" name="sim_recherche" value="{{ $simRecherche }}" placeholder="Nom ou ville cible">
            <label for="sim-ecole">Établissement cible (pour un transfert)</label>
            <select id="sim-ecole" name="sim_cible_ecole">
                <option value="">—</option>
                @foreach ($ciblesEcoles as $e)
                    <option value="{{ $e->id }}" @selected(request('sim_cible_ecole') === $e->id)>{{ $e->name }}</option>
                @endforeach
            </select>
            <label for="sim-site">Site cible (pour une fusion)</label>
            <select id="sim-site" name="sim_cible_site">
                <option value="">—</option>
                @foreach ($ciblesSites as $cs)
                    <option value="{{ $cs->id }}" @selected(request('sim_cible_site') === $cs->id)>{{ $cs->institution->name }} · {{ $cs->displayName() }} ({{ $cs->publication->value }}@if ($cs->public_number), nº {{ $cs->public_number }}@endif)</option>
                @endforeach
            </select>
            <button type="submit" class="secondaire">Simuler l’impact (sans modifier la base)</button>
        </form>

        @if ($simulation)
            <article class="dossier">
                <h3>Résultat de simulation · {{ $simulation['libelle'] }}</h3>
                <p><strong>Simulation seule — aucune donnée modifiée.</strong></p>
                <p>Adresses : {{ $simulation['adresses']['effet_adresse'] ?? 'Aucun changement d’adresse identifié.' }} ({{ $simulation['adresses']['declencheur_bdd'] }})</p>
                <ul>
                    @foreach ($simulation['objets_touches'] as $cle => $nb)
                        <li>{{ str_replace('_', ' ', $cle) }} : <strong>{{ $nb }}</strong></li>
                    @endforeach
                </ul>
                @if ($simulation['risques'] !== [])
                    <h4>Points d’arbitrage et risques détectés</h4>
                    <ul>
                        @foreach ($simulation['risques'] as $risque)
                            <li>{{ $risque }}</li>
                        @endforeach
                    </ul>
                @else
                    <p>Aucun blocage critique repéré en simulation sur les données actuelles.</p>
                @endif
            </article>
        @endif
    </section>
</x-mise-en-page>
