<x-mise-en-page titre="Publication des fiches">
    <h2>Horaires approuvés</h2>
    @forelse ($propositions as $p)
        <article>
            <h3>{{ $p->campus->institution->name }} · {{ $p->campus->displayName() }}</h3>
            <p>{{ $p::libelle($p->shifts) }}</p>
            <p>{{ $p::ETATS[$p->status] }}</p>
            @if ($p->status === 'acceptee' && $p->campus->private_status !== 'ouvert')
                <p>Espace de l’école suspendu : la publication attend sa réouverture.</p>
            @elseif ($p->status === 'acceptee')
                <form method="post" action="{{ route('admin.publication.publier', $p) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $p->revision }}">
                    @if (!$p->campus->public_number)
                        <p>Cette première publication montrera aussi le nom et le site de l’école.</p>
                    @endif
                    <button>Publier les horaires</button>
                </form>
            @endif
        </article>
    @empty
        <p>Aucune publication en attente.</p>
    @endforelse
    {{ $propositions->links() }}
    <h2>Visibilité des fiches</h2>
    @foreach ($sites as $site)
        <article>
            <h3>{{ $site->institution->name }} · {{ $site->displayName() }}</h3>
            @if ($site->public_number && $site->publication->value === 'publiee')
                <p><a href="{{ $site->adressePublique() }}/">Voir la fiche nº {{ $site->public_number }}</a></p>
            @elseif ($site->publication->value === 'brouillon')
                <p>Brouillon</p>
            @elseif ($site->publication->value === 'publiee')
                <p>Adresse historique à vérifier</p>
            @else
                <p>Fiche retirée</p>
            @endif
            <details>
                <summary>Changer la visibilité</summary>
                <p>Les accès privés resteront inchangés. Le retrait annule les propositions en cours.</p>
                <form method="post" action="{{ route($site->publication->value === 'retiree' ? 'admin.publication.reprendre' : 'admin.publication.retirer', $site) }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ $site->page_version }}">
                    <label>Motif privé <textarea name="motif" maxlength="500" required></textarea></label>
                    <button class="secondaire">{{ $site->publication->value === 'retiree' ? 'Reprendre en brouillon' : 'Retirer la fiche' }}</button>
                </form>
            </details>
        </article>
    @endforeach
    {{ $sites->links() }}
    <p><a href="{{ route('admin') }}">Administration</a></p>
</x-mise-en-page>
