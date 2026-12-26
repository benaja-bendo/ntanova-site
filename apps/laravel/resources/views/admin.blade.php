@use('App\Actions\Pilotage\DemandesATraiter')
@php($enErreur = $errors->any())
<x-mise-en-page titre="À traiter">
    @if (session('suite'))
        @php([$geste, $adresse] = session('suite'))
        <p><a href="{{ $adresse }}">{{ $geste }}</a></p>
    @endif
    @if ($dejaTraitee)
        <x-ui.message role="status">Cette demande n’attend plus ta décision : elle est déjà traitée, ou elle attend l’école.</x-ui.message>
    @endif
    @if ($ouverte)
        <div class="a-traiter" @if ($choisie) data-choisie @elseif ($reprise) data-reprise @endif>
            <x-ui.filtres :choix="DemandesATraiter::FILTRES" :nombres="$nombres" :actif="$filtre"/>
            <div class="file">
                @if ($lignes->isEmpty())
                    <p>{{ $filtre ? DemandesATraiter::RIEN[$filtre] : 'Rien de plus ici' }}.</p>
                @endif
                <ol class="liste-demandes" aria-label="Demandes">
                    @foreach ($lignes as $ligne)
                        <x-ui.ligne-demande :ligne="$ligne" :adresse="route('admin', $place + ['demande' => $ligne->cle])" :ouverte="$ligne->cle === $ouverte->cle"
                            :premiere="$loop->first && $lignes->onFirstPage()" :rouge="! $enErreur && $ligne->cle === $premierRetrait"/>
                    @endforeach
                </ol>
                {{ $lignes->links() }}
            </div>
            <div class="demande-ouverte" data-ouverte="{{ $ouverte->cle }}">
                <p class="demande-liens">
                    <a class="retour-liste" href="{{ route('admin', $place + ['suite' => $ouverte->cle]) }}#ligne-{{ $ouverte->cle }}">Retour à la liste</a>
                    @if ($dossier)
                        <a href="{{ $dossier }}">Ouvrir le dossier</a>
                    @endif
                </p>
                {{-- Au clavier, la suite commence ici ; un champ à corriger passe avant. --}}
                <h2 tabindex="-1" @class(['nom-long' => mb_strlen($ouverte->nom) > 60]) @if ($choisie && ! $errors->hasAny(['message', 'motif']) && ! session('zones')) autofocus @endif>{{ $ouverte->nom }}</h2>
                <p class="ligne-lieu">{{ implode(' · ', array_filter([$ouverte->lieu, $ouverte->numero ? 'nº '.$ouverte->numero : null])) }}</p>
                {{-- Le rouge est dans la liste ; au téléphone, où la demande se lit seule, il passe ici. --}}
                @include($demande['vue'], $demande['donnees'] + ['rouge' => ! $enErreur && $choisie && $ouverte->cle === $premierRetrait])
            </div>
        </div>
        @vite('resources/js/a-traiter.js')
    @else
        <x-ui.filtres :choix="DemandesATraiter::FILTRES" :nombres="$nombres" :actif="$filtre"/>
        @if ($nombres['tout'] === 0)
            <x-ui.bloc :titre="$nombreGardees ? 'Rien à traiter pour l’instant' : 'Tout est à jour'" class="tout-fait">
                <p>{{ $nombreGardees ? 'Ce qui reste attend la fin d’un désaccord.' : 'Aucune demande n’attend ta réponse.' }}</p>
                @if ($reperes)
                    @php([$sansHoraires, $sansPrix] = [$reperes['horaires'], $reperes['prix']])
                    @if ($sansHoraires + $sansPrix > 0)
                        <p>Si tu as un moment, complète une page : {{ $sansHoraires < 2 ? $sansHoraires.' école n’a' : $sansHoraires.' écoles n’ont' }} aucun horaire et {{ $sansPrix < 2 ? $sansPrix.' n’a' : $sansPrix.' n’ont' }} aucun prix.</p>
                    @endif
                    <p><x-ui.bouton :href="route('admin.catalogue.index')">Voir les écoles</x-ui.bouton></p>
                @endif
            </x-ui.bloc>
        @else
            <x-ui.bloc :titre="DemandesATraiter::RIEN[$filtre]">
                <p>{{ $nombres['tout'] === 1 ? 'Il reste une demande ailleurs dans ta liste.' : 'Il reste '.$nombres['tout'].' demandes dans ta liste.' }}</p>
                <p><x-ui.bouton :href="route('admin')">Voir toute la liste</x-ui.bouton></p>
            </x-ui.bloc>
        @endif
    @endif

    @include('admin.a-traiter.en-attente', ['dossier' => false, 'choisir' => fn (string $cle): string => route('admin', ['demande' => $cle]), 'lien' => fn (string $adresse): string => $adresse])

    @if ($ecoles && ($ecoles['attente'] || $ecoles['reponses']))
        <section class="cote-ecoles" aria-labelledby="titre-ecoles">
            <h2 id="titre-ecoles">Du côté des écoles</h2>
            @foreach ($ecoles['reponses'] as $reponse)
                <article class="dossier">
                    <h3><a href="{{ $reponse['adresse'] }}">{{ $reponse['nom'] }}</a></h3>
                    <p>{{ $reponse['changement'] }}</p>
                    <p><x-ui.etat>{{ $reponse['etat'] }}</x-ui.etat></p>
                    @if ($reponse['retire'])<p>{{ $reponse['retire'] }}</p>@endif
                    @if ($reponse['raison'])<p data-texte-envoye>Sa raison : « {{ $reponse['raison'] }} »</p>@endif
                    <p class="indication">{{ $reponse['quand'] }}. {{ $reponse['effet'] }}.</p>
                </article>
            @endforeach
            @foreach ($ecoles['attente'] as $etat)
                <p><a href="{{ $etat['adresse'] }}">{{ $etat['libelle'] }} : {{ $etat['nombre'] }}</a></p>
            @endforeach
        </section>
    @endif

    @if ($reperes)
        <section class="reperes" aria-labelledby="titre-reperes">
            <h2 id="titre-reperes">L’annuaire aujourd’hui</h2>
            <ul>
                @foreach (['en_ligne' => 'en ligne', 'confirmees' => 'confirmées par l’école', 'horaires' => 'sans horaires', 'prix' => 'sans prix'] as $cle => $libelle)
                    <li><a href="{{ route('admin.catalogue.index', ['liste' => $cle]) }}"><strong>{{ $reperes[$cle] }}</strong> {{ $libelle }}</a></li>
                @endforeach
            </ul>
        </section>
    @endif
</x-mise-en-page>
