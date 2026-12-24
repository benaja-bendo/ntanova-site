@php($ecrit = old('demande') === $item->id ? [old('geste') => old('message')] : [])
<x-ui.demande :demande="$suivi->demande">
    <x-slot:alerte>
        @if ($suivi->conflit)<x-conflit :conflit="$suivi->conflit" :refuser="$suivi->peutRefuser" :preciser="$suivi->peutPreciser"/>@endif
    </x-slot:alerte>
    <x-slot:suite>
        @foreach ($item->dialogue ?? [] as $message)
            <p><strong>{{ ['preciser' => 'Précision demandée', 'repondre' => 'Réponse', 'refuser' => 'Motif du refus'][$message['geste']] }}</strong><br>{{ $message['texte'] }}</p>
        @endforeach
    </x-slot:suite>
    @foreach (['preciser' => $suivi->peutPreciser, 'refuser' => $suivi->peutRefuser] as $geste => $permis)
        @if ($permis)
            <form method="post" action="{{ $suivi->action }}">
                @csrf
                <input type="hidden" name="geste" value="{{ $geste }}">
                <input type="hidden" name="revision" value="{{ $item->revision }}">
                <x-ui.champ nom="message" :id="$geste.'-'.$item->id" :libelle="$geste === 'preciser' ? 'Précision demandée' : 'Motif du refus'" :value="$ecrit[$geste] ?? ''" :fautif="isset($ecrit[$geste])" required maxlength="500"/>
                @if ($geste === 'preciser')<x-ui.bouton second>Demander une précision</x-ui.bouton>@else<button type="submit" value="refuser">Refuser</button>@endif
            </form>
        @endif
    @endforeach
</x-ui.demande>
