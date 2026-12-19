<x-mise-en-page titre="Les écoles" :public="true">
    @forelse ($sites as $site)
        <article>
            <h2><a href="{{ $site->adressePublique() }}/">{{ $site->institution->name }}@if ($site->label) · {{ $site->label }}@endif</a></h2>
            <p>École nº {{ $site->public_number }}</p>
        </article>
    @empty
        <p>Il n’y a pas encore de fiche à consulter.</p>
    @endforelse
    {{ $sites->links() }}
    <p><a href="{{ route('signalements.index') }}">Signaler une école absente</a></p>
</x-mise-en-page>
