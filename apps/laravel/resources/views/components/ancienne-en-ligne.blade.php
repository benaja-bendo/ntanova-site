@props(['ancienne', 'site', 'rubrique', 'aUnCompte' => false, 'siteANommer' => null, 'masque' => false])
@use('App\Enums\RubriquePublique')
@use('App\Support\Demandes\Place')
@use('App\Support\Enseignement')
{{-- Une valeur reprise de l'ancien site, sans accord noté ici : elle se montre et se retire comme un accord. --}}
@php
    $frais = $rubrique === RubriquePublique::Frais;
    $plusieurs = count($ancienne['lignes']) > 1;
    $maPage = '« Page publique »'.($siteANommer === null ? '' : ' du site « '.$siteANommer.' »');
    $ceci = $frais ? ($plusieurs ? 'ces prix' : 'ce prix') : 'ce numéro';
@endphp
<x-ui.bloc aria-labelledby="titre-enligne">
    <h2 id="titre-enligne">{{ $masque ? 'Ce numéro n’est plus sur la page' : 'Aujourd’hui en ligne' }}</h2>
    @if ($masque)<p>Il a été masqué tout de suite, à la suite d’un retrait urgent.</p>@endif
    @foreach ($ancienne['lignes'] as $ligne)
        <p><strong>{{ $rubrique->affichage($ligne) }}</strong></p>
    @endforeach
    <p>Repris de l’ancien site · Publication autorisée le {{ collect($ancienne['dates'])->map(fn (string $jour): string => Enseignement::date($jour))->join(', ', ' et le ') }}.</p>
    @if ($masque)
        {{-- Le retrait est déjà demandé : il se termine dans « À traiter ». --}}
    @elseif ($aUnCompte)
        <p>C’est à l’école de décider pour {{ $ceci }}.{{ $frais ? ' Dans son espace, sa direction '.($plusieurs ? 'les' : 'le').' retire depuis '.$maPage.', puis « Frais de scolarité ».' : ' Dans son espace, '.$maPage.' lui permet d’en demander le retrait urgent.' }}</p>
    @else
        <details class="reponse-refus" @if ($errors->has('motif')) open @endif>
            <summary>Retirer {{ $ceci }}</summary>
            <form method="post" action="{{ Place::garder(route('admin.accords.retirer-ancienne', [$site, $rubrique])) }}">
                @csrf
                <input type="hidden" name="ancienne" value="{{ $ancienne['preuve'] }}">
                <p>{{ $frais ? ($plusieurs ? 'Seuls ces prix quittent la page.' : 'Seul ce prix quitte la page.') : 'Seul ce numéro quitte la page.' }} La page, elle, reste en ligne.</p>
                @if ($ancienne['enseigne'])
                    <p>L’enseigne porte un autre numéro, {{ $rubrique->affichage($ancienne['enseigne']) }} : la page le montrera à la place, avec sa mention « enseigne ».</p>
                @endif
                <label for="motif-ancienne">Raison du retrait, gardée en privé (obligatoire)</label>
                <textarea id="motif-ancienne" name="motif" rows="2" maxlength="300" required>{{ old('ancienne') !== null ? old('motif') : '' }}</textarea>
                <x-erreur champ="motif" viser/>
                <button class="secondaire">Retirer {{ $ceci }}</button>
            </form>
        </details>
    @endif
</x-ui.bloc>
