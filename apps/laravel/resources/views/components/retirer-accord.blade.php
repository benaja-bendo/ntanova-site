@use('App\Support\Demandes\Place')
@props(['item', 'partout' => false])
{{-- NTanova retire tout de suite, même un accord confirmé par l'école : la raison est alors lue par elle. --}}
<details class="reponse-refus" @if ($errors->has('motif')) open @endif>
    <summary>Retirer cet accord</summary>
    <form method="post" action="{{ Place::garder(route('admin.accords.traiter', $item)) }}">
        @csrf
        <input type="hidden" name="revision" value="{{ $item->revision }}">
        <label for="motif-{{ $item->id }}">Raison du retrait{{ $item->note() && $item->confirmed_at === null ? ', gardée en privé' : ', que l’école lira' }} (obligatoire)</label>
        <textarea id="motif-{{ $item->id }}" name="motif" rows="2" maxlength="300" required></textarea>
        <x-erreur champ="motif" viser/>
        @if ($partout)
            <label><input type="checkbox" name="partout" value="1"> Masquer ce numéro partout, même relevé sur l’enseigne</label>
            <p class="indication">Sans cette case, ce numéro reste sur la page avec la mention « relevé sur l’enseigne ».</p>
        @endif
        <button name="geste" value="retirer" class="secondaire">Retirer</button>
    </form>
</details>
