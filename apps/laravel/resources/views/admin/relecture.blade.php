@use('App\Support\Demandes\SuiviHoraires')
<x-mise-en-page titre="Relire les horaires">
    <p><x-ui.vers-a-traiter/></p>
    @if ($propositions->isNotEmpty())<h2>Demandes à suivre ({{ $propositions->total() }})</h2>@endif
    @forelse ($propositions as $item)
        @include('admin.a-traiter.horaires', ['suivi' => SuiviHoraires::pour($item, $item->campus, auth()->user(), $droits)])
    @empty
        <x-ui.vide>Aucun horaire à relire.</x-ui.vide>
    @endforelse
    {{ $propositions->links() }}
</x-mise-en-page>
