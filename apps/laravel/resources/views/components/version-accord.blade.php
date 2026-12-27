@props(['item', 'ecole' => false, 'desaccord' => false])
@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Support\Enseignement')
<p><strong>{{ $item->section->titre() }}{{ $ecole ? '' : ' · version '.$item->edition }}</strong></p>
@foreach ($item->lignes() as $ligne)
    <p>{{ $item->section->affichage($ligne) }}</p>
@endforeach
@if ($item->note())
    {{-- Le nom de la personne et la preuve notée restent chez NTanova. --}}
    <p>Accord donné à NTanova le {{ Enseignement::date($item->jour()) }} · {{ ContenuRubrique::FONCTIONS_ACCORD[$item->evidence['fonction'] ?? ''] ?? 'Fonction non précisée' }} · {{ ContenuRubrique::CANAUX_ACCORD[$item->evidence['canal'] ?? ''] ?? 'Moyen non précisé' }}.</p>
    @if ($item->confirmed_at)
        <p>Confirmé par l’école le {{ $item->confirmed_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}.</p>
    @endif
@else
    <p>Accord donné dans l’espace école le {{ $item->agreed_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY [à] HH[ h ]mm') }}.</p>
@endif
@if(isset($item->payload['fin']))<p>Dernier jour autorisé · {{ Enseignement::date($item->payload['fin']) }}</p>@endif
<p><x-ui.etat :ton="$item->pastille($ecole)">{{ $ecole ? DesaccordOuvert::etatPourEcole($item, $desaccord) : DesaccordOuvert::etatPourNtanova($item, $desaccord) }}</x-ui.etat></p>
@if ($ecole && $desaccord && DesaccordOuvert::gardePourEcole($item))<p>{{ DesaccordOuvert::POUR_ECOLE }}</p>@endif
