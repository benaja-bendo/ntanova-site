@php($cible=route($item->kind==='famille'?'famille.traiter':'scolarite.traiter',[$mandat,$site,$item]))
@if ($item->kind==='famille' && in_array($item->status,['demande','actif','suspendu'],true))
    @include('famille.decision')
@elseif ($item->status==='demande')
    <details>
        <summary>Vérifier et rattacher</summary>
        <form method="post" action="{{ $cible }}">
            @csrf
            <input type="hidden" name="revision" value="{{ $item->revision }}">
            <label>Inscription correspondante
                <select name="inscription" required>
                    <option value="">Choisir le dossier vérifié</option>
                    @foreach ($item->correspondances as $inscription)
                        <option value="{{ $inscription->id }}">{{ $inscription->dossier->alias }} · {{ $inscription->groupe->libelle() }}</option>
                    @endforeach
                </select>
            </label>
            <x-controle-inscription/>
            <button name="geste" value="accepter">Confirmer le lien</button>
        </form>
    </details>
@endif
<form method="post" action="{{ $cible }}">
    @csrf
    <input type="hidden" name="revision" value="{{ $item->revision }}">
    @if (in_array($item->status,['demande','precision'],true))
        <label>Message au demandeur <textarea name="message" maxlength="300" required></textarea></label>
        <button name="geste" value="preciser" class="secondaire">Demander une précision</button>
        <button name="geste" value="refuser">Refuser</button>
    @else
        <button name="geste" value="retirer">Retirer ce lien</button>
    @endif
</form>
