@use('App\Actions\Rubriques\MotRetire')
@props(['site', 'item' => null, 'ecole' => false])
{{-- Avant d'écrire, de confirmer, d'accepter ou de publier un mot. Ni le nom de la personne, ni ce qu'elle a demandé. --}}
@if ($item === null || ($item->section === 'mot_direction' && $item->operation === 'enregistrer'))
    @if ($retire = MotRetire::avertissement($site, $item?->payload['apres']['statement_body'] ?? null))
        <x-ui.message><strong>{{ $retire }}</strong> {{ match (true) {
            $retire === MotRetire::REVIENT => $ecole ? 'Ne le remettez que si cette personne est d’accord.' : 'Ne le remets que si cette personne est d’accord.',
            default => $ecole ? 'Relisez que ce texte ne parle plus d’elle.' : 'Relis que ce texte ne parle plus d’elle.',
        } }}</x-ui.message>
    @endif
@endif
