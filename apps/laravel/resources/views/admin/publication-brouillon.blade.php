@use('App\Actions\Rubriques\ComparerRubrique')
@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Actions\Rubriques\ElementRubrique')
@use('App\Enums\Publication')
@use('App\Support\Enseignement')
@php
    $acteur = auth()->user();
    $brouillon = $site->publication === Publication::Brouillon;
    $manques = array_keys(array_filter([
        'le nom et le type de l’établissement' => ! $diagnostic['criteres']['identite'],
        'la ville' => ! $diagnostic['criteres']['localite'],
        'un niveau, une formation, un horaire ou un repère' => ! $diagnostic['criteres']['info_utile'],
        'un espace privé ouvert' => ! $diagnostic['criteres']['prive_ouvert'],
    ]));
@endphp
<x-mise-en-page :titre="'Première publication · '.$site->institution->name">
    <p>
        <a class="lien-compte" href="{{ route('admin.catalogue.index') }}">Catalogue</a> ·
        <a href="{{ route('admin.rubriques.ma-page', $site) }}">Compléter cette page</a>
    </p>

    <p class="contexte">
        <strong>{{ $site->institution->name }}</strong>
        @if ($site->label) · {{ $site->label }}@endif
        · {{ Str::ucfirst($site->publication->libelle()) }}
        @if ($site->public_number) · nº {{ $site->public_number }}@endif
    </p>

    @if ($diagnostic['blocage_representation'])
        <p class="erreur" role="alert">{{ $diagnostic['blocage_representation'] }}</p>
    @endif
    @if ($brouillon)
        <p class="ma-page-barre"><a class="action" href="{{ $preparee ? '#publier' : '#preparation' }}">{{ $preparee ? 'Relire et publier' : 'Préparer la publication' }}</a></p>
        @if ($manques)
            <p class="attention">Il manque pour publier : {{ implode(' ; ', $manques) }}.</p>
        @endif
        @if ($depassee)
            <p class="attention">Le brouillon a changé depuis la dernière préparation : préparez la publication de nouveau.</p>
        @endif
    @endif

    @if ($preparee && $brouillon)
        @php
            $memeAuteur = $preparee->author_id === $acteur->id;
            $peutPublier = $memeAuteur ? ($peutPublierFondateur && $diagnostic['blocage_representation'] === null) : $peutDeciderEtPublier;
        @endphp
        <section class="dossier" id="publier" aria-labelledby="titre-publier">
            <h2 id="titre-publier" class="mt-0">Ce que dira la page</h2>
            @include('admin.publication.fiche')
            @foreach ($retenues as $prop)
                <details @unless (in_array($prop->section, ElementRubrique::DANS_LA_FICHE, true)) open @endunless>
                    <summary>{{ ContenuRubrique::resume($prop) }}</summary>
                    <x-comparaison :comparaison="app(ComparerRubrique::class)->handle($prop, $site)"/>
                    <x-alerte-enseigne :item="$prop"/>
                </details>
            @endforeach
            @if ($preparee->snapshot['propositions_exclues'] ?? [])
                <p><strong>Laissé de côté :</strong> {{ implode(' ; ', array_column($preparee->snapshot['propositions_exclues'], 'resume')) }}.</p>
            @endif
            @if (count($preparee->snapshot['sites_touches'] ?? []) > 1)
                <p class="attention">Le nom et le type de l’établissement changent aussi sur ses autres sites : {{ collect($preparee->snapshot['sites_touches'])->map(fn (array $s): string => $s['libelle'].' ('.$s['ville'].')')->implode(', ') }}.</p>
            @endif
            @php($jour = $preparee->source_date ? Enseignement::date($preparee->source_date->toDateString()) : null)
            <p class="indication">Source : {{ $preparee->source_label }}@if ($jour && ! str_contains($preparee->source_label, $jour)), {{ $jour }}@endif<br>{{ $preparee->scope_note }}</p>
            @if ($peutPublier)
                <form method="post" action="{{ route('admin.catalogue.publier.decider', [$site, $preparee]) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $preparee->revision }}">
                    @if ($memeAuteur)<input type="hidden" name="mode_fondateur" value="1">@endif
                    <label><input type="checkbox" name="confirmer" value="1" required> J’ai relu : la page peut paraître telle quelle.</label>
                    <button type="submit">Publier cette page</button>
                </form>
            @elseif ($memeAuteur && ! $peutPublierFondateur)
                <p class="attention">Vous avez préparé cette publication : une autre personne habilitée doit la relire et la publier.</p>
            @elseif (! $diagnostic['blocage_representation'])
                <p class="attention">Vos droits actuels ne permettent pas de publier cette page.</p>
            @endif
        </section>
    @elseif ($brouillon)
        <section class="dossier" aria-labelledby="titre-fiche">
            <h2 id="titre-fiche" class="mt-0">Ce que dit le brouillon</h2>
            @include('admin.publication.fiche')
        </section>
    @endif

    @if ($brouillon)
        @if ($preparee)
            <details class="dossier" id="preparation">
                <summary>Préparer autrement</summary>
                @include('admin.publication.preparer')
            </details>
        @else
            <section class="dossier" id="preparation" aria-labelledby="titre-preparer">
                <h2 id="titre-preparer" class="mt-0">Préparer la publication</h2>
                <p>Rien ne paraît à cette étape : vous relirez la page entière avant de publier.</p>
                @include('admin.publication.preparer')
            </section>
        @endif
    @endif

    @if ($brouillon)
        <section class="dossier" aria-labelledby="titre-absents">
            <h2 id="titre-absents" class="mt-0">Ce qui ne paraîtra pas</h2>
            <ul>
                @foreach ([...$diagnostic['inconnus'], ...$diagnostic['ineligibles']] as $absent)
                    <li>{{ $absent }}</li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($diagnostic['rapports']->isNotEmpty())
        <h2>D’où viennent ces renseignements</h2>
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

    @if ($propositions->isNotEmpty())
        <h2>Préparations précédentes</h2>
        <ul>
            @foreach ($propositions as $p)
                <li>
                    {{ Enseignement::date($p->created_at) }} · <span class="pastille-etat {{ $p->pastille() }}">{{ $p->etat() }}</span> ·
                    {{ $p->source_label }}
                    @if ($p->founder_exception) · <em>Fondateur seul</em>@endif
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
