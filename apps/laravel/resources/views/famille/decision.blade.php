@php($revoir=in_array($item->status,['actif','suspendu'],true))
@php($listeFamiliale=$revoir?collect([$item->inscription]):$item->correspondances)
@forelse ($listeFamiliale as $inscription)
    @if (!$inscription->terminee())
        <details>
            <summary>{{ $revoir?'Réexaminer le lien':'Vérifier la représentation' }} · {{ $inscription->dossier->alias }} · {{ $inscription->groupe->libelle() }}</summary>
            <form method="post" action="{{ $cible }}">
                @csrf
                <input type="hidden" name="revision" value="{{ $item->revision }}">
                <input type="hidden" name="inscription" value="{{ $inscription->id }}">
                @if ($revoir && array_diff($item->autorisationFamiliale->permissions ?? [], array_keys(\App\Models\FamilyAuthorization::disponibles())))
                    <p>Des informations accordées auparavant relèvent d’un essai aujourd’hui en pause. Cette vérification les garde. Pour les retirer, retirez le lien.</p>
                @endif
                @include('famille.verification')
                <button name="geste" value="accepter">Confirmer le lien familial</button>
            </form>
        </details>
    @endif
@empty
    <x-ui.vide>Aucune inscription en cours ne correspond à cette demande.</x-ui.vide>
@endforelse
@if ($item->status==='actif' && !$item->inscription->terminee())
    <form method="post" action="{{ $cible }}">
        @csrf
        <input type="hidden" name="revision" value="{{ $item->revision }}">
        <button class="secondaire" name="geste" value="suspendre">Suspendre ce lien contesté</button>
    </form>
@endif
