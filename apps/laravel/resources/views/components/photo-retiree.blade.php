@use('App\Actions\Rubriques\PhotoRetiree')
@props(['item', 'site', 'ecole' => false])
{{-- Une photo qui revient après la demande d'une personne : l'école le lit avant de confirmer, NTanova avant d'accepter et de publier. --}}
@if (PhotoRetiree::surDemande($item, $site))
    <x-ui.message><strong>Cette photo a été retirée à la demande d’une personne.</strong> {{ $ecole ? 'Ne la remettez que si cette personne est d’accord.' : 'Ne la remets que si cette personne est d’accord.' }}</x-ui.message>
@endif
