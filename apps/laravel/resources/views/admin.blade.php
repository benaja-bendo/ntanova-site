@use('App\Actions\Pilotage\DemandesATraiter')
<x-mise-en-page titre="À traiter">
    <x-ui.filtres :choix="DemandesATraiter::FILTRES" :nombres="$nombres" :actif="$filtre"/>
    @if ($lignes->isNotEmpty())
        <ol class="liste-demandes" aria-label="Demandes">
            @foreach ($lignes as $ligne)
                <x-ui.ligne-demande :ligne="$ligne" :adresse="$ligne->adresse" :rouge="$ligne->cle === $premierRetrait"/>
            @endforeach
        </ol>
        {{ $lignes->links() }}
    @elseif ($nombres['tout'] === 0)
        <x-ui.bloc titre="Tout est à jour" class="tout-fait">
            <p>Aucune demande n’attend ta réponse.</p>
            @if ($catalogue)
                <p>Si tu as un moment, complète la page d’une école.</p>
                <p><x-ui.bouton :href="route('admin.catalogue.index')">Voir les écoles</x-ui.bouton></p>
            @endif
        </x-ui.bloc>
    @else
        <x-ui.bloc :titre="$filtre && $nombres[$filtre] === 0 ? ['relire' => 'Rien à relire', 'publier' => 'Rien à publier', 'verifier' => 'Rien à vérifier', 'messages' => 'Aucun message'][$filtre] : 'Rien de plus ici'">
            <p>{{ $nombres['tout'] === 1 ? 'Il reste une demande ailleurs dans ta liste.' : 'Il reste '.$nombres['tout'].' demandes dans ta liste.' }}</p>
            <p><x-ui.bouton :href="route('admin')">Voir toute la liste</x-ui.bouton></p>
        </x-ui.bloc>
    @endif

    @if ($ecoles && ($ecoles['attente'] || $ecoles['reponses']))
        <section class="cote-ecoles" aria-labelledby="titre-ecoles">
            <h2 id="titre-ecoles">Du côté des écoles</h2>
            @foreach ($ecoles['reponses'] as $reponse)
                <article class="dossier">
                    <h3><a href="{{ $reponse['adresse'] }}">{{ $reponse['nom'] }}</a></h3>
                    <p>{{ $reponse['changement'] }}</p>
                    <p><x-ui.etat>{{ $reponse['etat'] }}</x-ui.etat></p>
                    @if ($reponse['raison'])<p data-texte-envoye>Sa raison : « {{ $reponse['raison'] }} »</p>@endif
                    <p class="indication">{{ $reponse['quand'] }}. La page n’a pas changé.</p>
                </article>
            @endforeach
            @foreach ($ecoles['attente'] as $etat)
                <p><a href="{{ $etat['adresse'] }}">{{ $etat['libelle'] }} : {{ $etat['nombre'] }}</a></p>
            @endforeach
        </section>
    @endif
</x-mise-en-page>
