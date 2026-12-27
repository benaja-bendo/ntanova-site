@use('App\Support\Demandes\Place')
@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Support\Demandes\SuiviAccord')
@php($enDesaccord = DesaccordOuvert::parmi($accords->pluck('campus')->push($traitee?->campus)->filter()))
<x-mise-en-page titre="Accords de publication" :retour="Place::versATraiter()">
    @if ($traitee)
        <x-ui.demande-traitee :reste="$reste" :site="$traitee->campus">@include('admin.a-traiter.accord', ['item' => $traitee, 'suivi' => SuiviAccord::pour($traitee, $traitee->campus, auth()->user(), $droits + ['desaccord' => in_array($traitee->campus->institution_id, $enDesaccord, true)])])</x-ui.demande-traitee>
    @endif
    @if ($aRenouveler->isNotEmpty())
        <x-ui.bloc titre="À renouveler ({{ $aRenouveler->count() }})">
            <ul>
                @foreach ($aRenouveler as $accord)
                    <li>
                        <strong>{{ $accord->campus->institution->name }}</strong> · {{ $accord->campus->nomEtVille() }}<br>
                        {{ $accord->section->titre() }} : {{ $accord->expire() ? 'fini le '.App\Support\Enseignement::date($accord->payload['fin']).', la page ne le montre plus' : 'finit le '.App\Support\Enseignement::date($accord->payload['fin']) }}
                    </li>
                @endforeach
            </ul>
        </x-ui.bloc>
    @endif
    {{-- Une école vient d'être cherchée : ses réponses passent devant. Sinon, ce qui attend une décision se lit d'abord. --}}
    @if ($peutNoter && $ecole !== '')
        @include('admin.accords-noter')
    @endif
    <h2 id="suivante">{{ $traitee ? 'Ensuite : demandes' : 'Demandes' }} à suivre et accords en ligne ({{ $accords->total() }})</h2>
    @forelse ($accords as $item)
        @include('admin.a-traiter.accord', ['suivi' => SuiviAccord::pour($item, $item->campus, auth()->user(), $droits + ['desaccord' => in_array($item->campus->institution_id, $enDesaccord, true)])])
    @empty
        <x-ui.vide>Aucune autorisation à traiter.</x-ui.vide>
    @endforelse
    {{ $accords->links() }}
    @if ($peutNoter && $ecole === '')
        @include('admin.accords-noter')
    @endif
</x-mise-en-page>
