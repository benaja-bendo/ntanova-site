@use('App\Support\Demandes\Place')
@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Support\Demandes\SuiviHoraires')
@php($enDesaccord = DesaccordOuvert::parmi($propositions->pluck('campus')->push($traitee?->campus)->filter()))
<x-mise-en-page titre="Relire les horaires" :retour="Place::versATraiter()">
    @if ($traitee)
        <x-ui.demande-traitee :reste="$reste" :site="$traitee->campus">@include('admin.a-traiter.horaires', ['item' => $traitee, 'suivi' => SuiviHoraires::pour($traitee, $traitee->campus, auth()->user(), $droits + ['desaccord' => in_array($traitee->campus->institution_id, $enDesaccord, true)])])</x-ui.demande-traitee>
    @endif
    <h2 id="suivante">{{ $traitee ? 'Ensuite : demandes' : 'Demandes' }} à suivre ({{ $propositions->total() }})</h2>
    @forelse ($propositions as $item)
        @include('admin.a-traiter.horaires', ['suivi' => SuiviHoraires::pour($item, $item->campus, auth()->user(), $droits + ['desaccord' => in_array($item->campus->institution_id, $enDesaccord, true)])])
    @empty
        <x-ui.vide>Aucun horaire à relire.</x-ui.vide>
    @endforelse
    {{ $propositions->links() }}
</x-mise-en-page>
