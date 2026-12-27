@props(['item', 'site', 'ecole' => false, 'desaccord' => false])
@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Actions\Pages\ElementHoraires')
@use('App\Models\PageProposal')
@php
    $element = app(ElementHoraires::class);
    $ouverte = in_array($item->status, PageProposal::EN_COURS, true);
    $conflit = $ouverte ? $element->conflit($item, $site) : null;
@endphp
<p>
    @unless ($ouverte)<strong>{{ PageProposal::libelle($item->shifts) }}</strong><br>@endunless
    <x-ui.etat :ton="$item->pastille($ecole)">{{ $ecole ? DesaccordOuvert::etatPourEcole($item, $desaccord) : DesaccordOuvert::etatPourNtanova($item, $desaccord) }}</x-ui.etat> · demande du {{ $item->created_at->timezone('Africa/Brazzaville')->format('d/m/Y à H:i') }}
</p>
@if ($ecole && $desaccord && DesaccordOuvert::gardePourEcole($item))<p>{{ DesaccordOuvert::POUR_ECOLE }}</p>@endif
@if ($conflit)
    <x-conflit :conflit="$conflit" :ecole="$ecole"/>
@endif
@if ($ouverte)
    <x-comparaison :comparaison="$element->comparer($item, $site)" :niveau="3"/>
@else
    <details>
        <summary>Lire cette demande en entier</summary>
        <x-comparaison :comparaison="$element->comparer($item, $site)" :niveau="3"/>
    </details>
@endif
@foreach ($item->dialogue ?? [] as $message)
    <x-ui.message><strong>{{ ['preciser'=>'Question de NTanova', 'repondre'=>'Réponse de l’école', 'refuser'=>'Motif du refus'][$message['geste']] }}</strong><br>{{ $message['texte'] }}</x-ui.message>
@endforeach
