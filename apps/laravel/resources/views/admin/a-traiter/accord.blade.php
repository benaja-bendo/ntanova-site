@use('App\Support\Enseignement')
@use('App\Support\Demandes\Motif')
@php($ecrit = old('demande') === $item->id && old('geste') === $suivi->arreter ? (string) old('motif') : null)
<x-ui.demande :demande="$suivi->demande">
    <x-slot:suite>
        @unless ($suivi->demande->comparaison)
            @foreach ($item->lignes() as $ligne)
                <p>{{ $item->section->affichage($ligne) }}</p>
            @endforeach
            @if (isset($item->payload['fin']))<p>Dernier jour autorisé : {{ Enseignement::date($item->payload['fin']) }}</p>@endif
        @endunless
    </x-slot:suite>
    @if ($suivi->arreter)
        <form method="post" action="{{ $suivi->action }}">
            @csrf
            <input type="hidden" name="geste" value="{{ $suivi->arreter }}">
            <input type="hidden" name="revision" value="{{ $item->revision }}">
            <x-ui.champ nom="motif" :id="'motif-'.$item->id" libelle="{{ Motif::ACCORD }}" lignes="3" :fautif="$ecrit !== null" :autofocus="$ecrit !== null" required>{{ $ecrit }}</x-ui.champ>
            <button type="submit" value="refuser">{{ $suivi->arreter === 'refuser' ? 'Refuser' : 'Retirer cet accord' }}</button>
        </form>
    @endif
</x-ui.demande>
