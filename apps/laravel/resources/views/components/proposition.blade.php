@props(['item', 'site', 'ecole' => false, 'refuser' => false, 'preciser' => false])
@use('App\Actions\Pages\ElementHoraires')
@use('App\Models\PageProposal')
@php
    $element = app(ElementHoraires::class);
    $ouverte = in_array($item->status, PageProposal::EN_COURS, true);
    $conflit = $ouverte ? $element->conflit($item, $site) : null;
@endphp
<p>
    @unless ($ouverte)<strong>{{ PageProposal::libelle($item->shifts) }}</strong><br>@endunless
    <span class="pastille-etat {{ $item->pastille() }}">{{ $item->etat($ecole) }}</span> · demande du {{ $item->created_at->timezone('Africa/Brazzaville')->format('d/m/Y à H:i') }}
</p>
@if ($conflit)
    <x-conflit :conflit="$conflit" :ecole="$ecole" :refuser="$refuser" :preciser="$preciser"/>
@endif
@if ($ouverte)
    <x-comparaison :comparaison="$element->comparer($item, $site)"/>
@else
    <details>
        <summary>Lire cette demande en entier</summary>
        <x-comparaison :comparaison="$element->comparer($item, $site)"/>
    </details>
@endif
@foreach ($item->dialogue ?? [] as $message)
    <p class="attention"><strong>{{ ['preciser'=>'Question de NTanova', 'repondre'=>'Réponse de l’école', 'refuser'=>'Motif du refus'][$message['geste']] }}</strong><br>{{ $message['texte'] }}</p>
@endforeach
