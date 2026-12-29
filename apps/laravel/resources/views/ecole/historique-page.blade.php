@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Actions\Formations\ElementFormation')
@use('App\Actions\Pages\RefusRecus')
@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Models\CampusSectionProposal')
@use('App\Models\PageProposal')
@use('App\Support\Demandes\MotsDEtat')
@use('Illuminate\Support\Carbon')
@php($desaccord = DesaccordOuvert::sur($site))
<x-mise-en-page :mandat="$mandat" :titre="'Historique de la page publique · '.$site->displayName()" :ecole="$site->institution" :retour="['adresse' => $retourMaPage, 'libelle' => 'Page publique']">
    <h2>Rubriques ({{ $rubriques->count() }})</h2>
    @forelse ($rubriques as $item)
        <article class="dossier">
            <p>
                <strong>{{ CampusSectionProposal::TOUTES_RUBRIQUES[$item->section] ?? $item->section }}</strong>
                · {{ ContenuRubrique::detail($item) }}
                · <x-ui.etat :ton="$item->pastille(true)">{{ DesaccordOuvert::etatPourEcole($item, $desaccord) }}</x-ui.etat>
            </p>
            @if ($motif = RefusRecus::motif($item, $mandat !== null))<p><strong>Motif du refus :</strong> {{ $motif }}</p>@endif
            <p class="indication">
                Mis à jour le {{ $item->updated_at?->timezone('Africa/Brazzaville')->format('d/m/Y H:i') }}
            </p>
        </article>
    @empty
        <x-ui.vide>Aucune demande de rubrique enregistrée.</x-ui.vide>
    @endforelse

    <h2>Formations et groupes ({{ $formations->count() }})</h2>
    @forelse ($formations as $item)
        <article class="dossier">
            <p>
                <strong>{{ ElementFormation::resume($item) }}</strong>
                · <x-ui.etat :ton="$item->pastille(true)">{{ DesaccordOuvert::etatPourEcole($item, $desaccord) }}</x-ui.etat>
            </p>
            @if ($motif = RefusRecus::motif($item, $mandat !== null))<p><strong>Motif du refus :</strong> {{ $motif }}</p>@endif
        </article>
    @empty
        <x-ui.vide>Aucune demande sur les formations.</x-ui.vide>
    @endforelse

    <h2>Horaires ({{ $horaires->count() }})</h2>
    @forelse ($horaires as $item)
        <article class="dossier">
            <p>
                <strong>{{ PageProposal::libelle($item->shifts) }}</strong>
                · <x-ui.etat :ton="$item->pastille(true)">{{ DesaccordOuvert::etatPourEcole($item, $desaccord) }}</x-ui.etat>
            </p>
            @if ($motif = RefusRecus::motif($item, $mandat !== null))<p><strong>Motif du refus :</strong> {{ $motif }}</p>@endif
        </article>
    @empty
        <x-ui.vide>Aucune demande sur les horaires.</x-ui.vide>
    @endforelse

    <h2>Accords (téléphone et frais) ({{ $accords->count() + count($retraits) }})</h2>
    @foreach ($retraits as $retrait)
        <article class="dossier">
            <p>
                <strong>{{ $retrait['section']->titre() }}</strong> · repris de l’ancien site NTanova
                · <x-ui.etat ton="incomplet">{{ MotsDEtat::mot('ancienne_retiree', true) }}</x-ui.etat>
            </p>
            @if (in_array($retrait['section'], $lisibles, true))
                @foreach ($retrait['lignes'] as $ligne)<p>{{ $retrait['section']->affichage($ligne) }}</p>@endforeach
            @endif
            <p class="indication">Retiré le {{ Carbon::parse($retrait['date'])->timezone('Africa/Brazzaville')->format('d/m/Y H:i') }}</p>
        </article>
    @endforeach
    @forelse ($accords as $item)
        <article class="dossier">
            <p>
                <strong>{{ $item->section->titre() }}</strong>
                · <x-ui.etat :ton="$item->pastille(true)">{{ DesaccordOuvert::etatPourEcole($item, $desaccord) }}</x-ui.etat>
            </p>
            @if (in_array($item->section, $lisibles, true) && $motif = RefusRecus::motif($item, $mandat !== null))<p><strong>Motif du refus :</strong> {{ $motif }}</p>@endif
            @if (in_array($item->section, $lisibles, true))
                @foreach ($item->lignes() as $ligne)<p>{{ $item->section->affichage($ligne) }}</p>@endforeach
            @endif
            <p class="indication">{{ $item->dates() }}</p>
        </article>
    @empty
        @unless ($retraits)<x-ui.vide>Aucun accord enregistré.</x-ui.vide>@endunless
    @endforelse
</x-mise-en-page>
