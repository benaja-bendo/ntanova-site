@use('App\Models\PublicationAgreement')
@use('App\Support\Enseignement')
@php
    $ecrit = old('demande') === $item->id && old('geste') === $suivi->arreter ? (string) old('motif') : null;
    $enLigne = in_array($item->status, PublicationAgreement::EN_LIGNE, true);
@endphp
<x-ui.demande :demande="$suivi->demande">
    <x-slot:alerte>
        <dl class="qui-a-dit-oui">
            <div><dt>Qui a dit oui</dt><dd>{{ $suivi->oui['qui'] }}</dd></div>
            <div><dt>À quoi</dt><dd>{{ $suivi->oui['quoi'] }}</dd></div>
            <div><dt>Quand</dt><dd>{{ $suivi->oui['quand'] }}</dd></div>
        </dl>
    </x-slot:alerte>
    <x-slot:suite>
        @unless ($suivi->demande->comparaison)
            @foreach ($item->lignes() as $ligne)
                <p>{{ $item->section->affichage($ligne) }}</p>
            @endforeach
            @if (isset($item->payload['fin']))<p>Dernier jour autorisé : {{ Enseignement::date($item->payload['fin']) }}</p>@endif
        @endunless
    </x-slot:suite>
    @if ($suivi->arreter && $enLigne)
        {{-- Déjà en ligne : plus rien à décider, le retrait reste à portée sans prendre la place. --}}
        <details @if ($ecrit !== null) open @endif>
            <summary>Retirer cet accord</summary>
            @include('admin.a-traiter.accord-arreter')
        </details>
    @elseif ($suivi->arreter)
        @include('admin.a-traiter.accord-arreter')
    @endif
</x-ui.demande>
