@use('App\Support\Demandes\Place')
@use('App\Actions\Ecoles\VerifierRepresentationSite')
@use('App\Actions\Pages\FaireConfirmerPage')
@use('App\Actions\Rubriques\ComparerRubrique')
@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Actions\Rubriques\ElementRubrique')
@use('App\Enums\Publication')
@use('App\Models\CampusPublicationProposal')
@use('App\Support\Demandes\MotsDEtat')
@use('App\Support\Demandes\QuiAgit')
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
    $peutPublier = in_array($qui?->geste, QuiAgit::PUBLIENT, true);
    $peutEnvoyer = $qui?->geste === 'envoyer' && ! $personneNeRepond;
    // Ce qui ferme vraiment la mise en ligne. Un compte, lui, se dit avec le bouton qui envoie la page.
    $ferme = $diagnostic['blocage_representation'] === VerifierRepresentationSite::RELECTURE ? null : $diagnostic['blocage_representation'];
    $refus = $reponse?->raisonDuRefus();
@endphp
<x-mise-en-page :titre="($site->public_number ? 'Retour en ligne · ' : 'Première publication · ').$site->institution->name" :retour="Place::retour(route('admin.catalogue.site', $site), 'Dossier de l’école')">
    <nav aria-label="Autour de cette page">
        <a href="{{ Place::garder(route('admin.rubriques.ma-page', $site)) }}">Compléter cette page</a>
        <a href="{{ route('admin.catalogue.index') }}">Toutes les écoles</a>
    </nav>

    <p class="contexte">
        <strong>{{ $site->institution->name }}</strong>
        @if ($site->label) · {{ $site->label }}@endif
        · {{ Str::ucfirst($site->publication->libelle()) }}
        @if ($site->public_number) · nº {{ $site->public_number }}@endif
    </p>

    @if ($brouillon && $ferme)<x-ui.message><x-raison :phrase="$ferme" :ecole="$site->institution_id"/></x-ui.message>@endif
    @if ($brouillon && $aUnCompte && ! $ferme && ! $preparee && ! $depassee)
        <p>Cette école a un compte. Tu prépares sa page, elle la confirme, puis tu la publies.</p>
    @endif
    @if ($brouillon && ! $preparee && $reponse?->status === 'refusee')
        <x-ui.message><strong>{{ $reponse->accordRetire() ?? 'L’école a refusé cette page le '.Enseignement::date($reponse->updated_at).'.' }}</strong> @if ($refus)Sa raison : « {{ $refus }} »@endif Corrige, puis prépare la page de nouveau.</x-ui.message>
    @elseif ($brouillon && ! $preparee && $reponse?->status === 'sans_reponse')
        <x-ui.message>L’école n’a pas répondu en 30 jours. Prépare la page de nouveau pour la lui renvoyer.</x-ui.message>
    @endif
    @if ($brouillon)
        <p class="ma-page-barre"><x-ui.bouton href="{{ $preparee ? '#publier' : '#preparation' }}">{{ match (true) { ! $preparee => 'Préparer la publication', $peutPublier => 'Relire et publier', $peutEnvoyer => 'Relire et envoyer à l’école', default => 'Relire la page' } }}</x-ui.bouton></p>
        @if ($manques)
            <x-ui.message>Il manque pour publier : {{ implode(' ; ', $manques) }}.</x-ui.message>
        @endif
        @if ($depassee && ! $errors->has('demande'))
            <x-ui.message>{{ $reponse && in_array($reponse->status, CampusPublicationProposal::ENVOYEES, true) ? FaireConfirmerPage::CHANGEE : 'Le brouillon a changé depuis la dernière préparation : prépare la publication de nouveau.' }}</x-ui.message>
        @endif
    @endif

    @if ($preparee && $brouillon)
        <x-ui.bloc id="publier" aria-labelledby="titre-publier">
            <h2 id="titre-publier" class="mt-0">Ce que dira la page</h2>
            @include('admin.publication.fiche')
            @foreach ($retenues as $prop)
                <details @unless (in_array($prop->section, ElementRubrique::DANS_LA_FICHE, true)) open @endunless>
                    <summary>{{ ContenuRubrique::resume($prop) }}</summary>
                    <x-comparaison :comparaison="app(ComparerRubrique::class)->handle($prop, $site)"/>
                    <x-alerte-enseigne :item="$prop"/>
                    <x-photo-retiree :item="$prop" :site="$site"/>
                </details>
            @endforeach
            @if ($preparee->snapshot['propositions_exclues'] ?? [])
                <p><strong>Laissé de côté :</strong> {{ implode(' ; ', array_column($preparee->snapshot['propositions_exclues'], 'resume')) }}.</p>
            @endif
            @if (count($preparee->snapshot['sites_touches'] ?? []) > 1)
                <x-ui.message>Le nom et le type de l’établissement changent aussi sur ses autres sites : {{ collect($preparee->snapshot['sites_touches'])->pluck('libelle')->implode(' ; ') }}.</x-ui.message>
            @endif
            @php($jour = $preparee->source_date ? Enseignement::date($preparee->source_date->toDateString()) : null)
            <p class="indication">Source : {{ $preparee->source_label }}@if ($jour && ! str_contains($preparee->source_label, $jour)), {{ $jour }}@endif<br>{{ $preparee->scope_note }}</p>
            @if ($preparee->status === 'confirmee')
                <p><x-ui.etat ton="publie">L’école a confirmé cette page le {{ Enseignement::date($preparee->updated_at) }}</x-ui.etat></p>
            @elseif ($preparee->status === 'a_confirmer')
                <p><strong>L’école lit cette page.</strong> Elle peut répondre jusqu’au {{ Enseignement::date($preparee->confirmation_due_at) }}. Rien n’est en ligne avant.</p>
            @endif
            @if ($arrivees->isNotEmpty())
                <x-ui.message><strong>{{ $arrivees->count() > 1 ? 'Ces corrections sont arrivées après ta préparation : elles ne paraîtront pas.' : 'Cette correction est arrivée après ta préparation : elle ne paraîtra pas.' }}</strong> Pour {{ $arrivees->count() > 1 ? 'les ajouter' : 'l’ajouter' }}, <a href="#preparation">prépare la page de nouveau</a>.</x-ui.message>
                @foreach ($arrivees as $prop)
                    <details open>
                        <summary>{{ ContenuRubrique::resume($prop) }}</summary>
                        <x-comparaison :comparaison="app(ComparerRubrique::class)->handle($prop, $site)"/>
                    </details>
                @endforeach
            @endif
            @if ($peutPublier)
                @if ($preparee->status === 'a_confirmer')<p>Tu peux aussi la publier sans attendre : tu n’as rien écrit ici, ta relecture suffit.</p>@endif
                <form method="post" action="{{ Place::garder(route('admin.catalogue.publier.decider', [$site, $preparee])) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $preparee->revision }}">
                    @if ($qui->geste === 'publier_seul')<input type="hidden" name="mode_fondateur" value="1">@endif
                    <x-ui.confirmation name="confirmer">J’ai relu : la page peut paraître telle quelle.</x-ui.confirmation>
                    <button type="submit">Publier cette page</button>
                </form>
            @elseif ($personneNeRepond)
                <x-ui.message>{{ VerifierRepresentationSite::PERSONNE }}</x-ui.message>
                <p>{{ $manque }}</p>
            @elseif ($peutEnvoyer)
                <p>L’école lira cette page telle que les familles la verront, sans tes sources ni tes notes. Rien ne paraît avant son accord.</p>
                <form method="post" action="{{ Place::garder(route('admin.catalogue.publier.envoyer', [$site, $preparee])) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $preparee->revision }}">
                    <button type="submit">Envoyer à l’école</button>
                </form>
                <p class="indication">{{ $manque }}</p>
            @elseif ($preparee->status !== 'a_confirmer' && $qui->attend && $qui->attend !== $ferme)
                <x-ui.message><x-raison :phrase="$qui->attend" :ecole="$site->institution_id"/></x-ui.message>
            @endif
        </x-ui.bloc>
    @elseif ($brouillon)
        <x-ui.bloc aria-labelledby="titre-fiche">
            <h2 id="titre-fiche" class="mt-0">Ce que dit le brouillon</h2>
            @include('admin.publication.fiche')
        </x-ui.bloc>
    @endif

    @if ($brouillon)
        @if ($preparee)
            <details class="dossier" id="preparation" @if ($arrivees->isNotEmpty()) open @endif>
                <summary>Préparer autrement</summary>
                @if ($preparee->assistee())<p>Une nouvelle préparation remplace celle que l’école a reçue : elle devra lire la nouvelle.</p>@endif
                @include('admin.publication.preparer')
            </details>
        @else
            <x-ui.bloc id="preparation" aria-labelledby="titre-preparer">
                <h2 id="titre-preparer" class="mt-0">Préparer la publication</h2>
                <p>Rien ne paraît à cette étape. Tu reliras ensuite la page entière{{ $aUnCompte ? ', puis tu l’enverras à l’école' : '' }}.</p>
                @include('admin.publication.preparer')
            </x-ui.bloc>
        @endif
    @endif

    @if ($brouillon)
        <x-ui.bloc aria-labelledby="titre-absents">
            <h2 id="titre-absents" class="mt-0">Ce qui ne paraîtra pas</h2>
            <ul>
                @foreach ([...$diagnostic['inconnus'], ...$diagnostic['ineligibles']] as $absent)
                    <li>{{ $absent }}</li>
                @endforeach
            </ul>
        </x-ui.bloc>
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
                    {{ Enseignement::date($p->created_at) }} · @if ($p->id === $idDepassee)<x-ui.etat ton="incomplet">{{ MotsDEtat::mot('page_depassee', false) }}</x-ui.etat>@else<x-ui.etat :ton="$p->pastille()">{{ $p->etat() }}</x-ui.etat>@endif ·
                    {{ $p->source_label }}
                    @if ($p->founder_exception) · <em>Fondateur seul</em>@endif
                    @if ($p->attendControle() && app(\App\Support\SitePublic::class)->origine())
                        <form method="post" action="{{ Place::garder(route('admin.catalogue.publier.constater', [$site, $p])) }}">
                            @csrf
                            <x-ui.bouton second>Vérifier maintenant</x-ui.bouton>
                        </form>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</x-mise-en-page>
