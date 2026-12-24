<x-mise-en-page :mandat="$mandat" titre="Confirmer la page">
    <x-contexte :mandat="$mandat"/>
    <h2>{{ $site->institution->name }} · {{ $site->displayName() }}</h2>
    <p>École nº {{ $site->public_number }}</p>
    <p>{{ \App\Models\PageProposal::libelle($site->shifts) }}</p>
    @foreach ($rubriques as $section=>$rubrique)
        <h3>{{ \App\Enums\RubriquePublique::from($section)->titre() }}</h3>
        @foreach ($rubrique['lignes'] as $ligne)<p>{{ $ligne }}</p>@endforeach
    @endforeach
    <p><a href="{{ $site->adressePublique() }}/">Consulter la page publique</a></p>
    <p><x-niveau :niveau="$niveau->niveau"/></p>
    @if ($niveau->tenue())
        <p>Page confirmée le {{ \App\Support\Enseignement::date($niveau->oui->confirmed_at) }}. Vos propres changements gardent cette mention. Si NTanova modifie la page sans votre accord, elle attendra une nouvelle confirmation.</p>
        <x-affiche-ecole :etat="$affiche" :site="$site"/>
    @else
        <p>Après votre confirmation, la page dira « Tenue par l’école ».</p>
        <p>Consultez la page publique avant de confirmer l’ensemble de son contenu. Chaque numéro ou tarif exige son propre accord.</p>
        <form method="post">
            @csrf
            <input type="hidden" name="preuve" value="{{ $empreinte }}">
            <label><input type="checkbox" name="confirmation" value="1" required> Je confirme les informations visibles sur cette page.</label>
            <button>Confirmer cette page</button>
        </form>
    @endif
</x-mise-en-page>
