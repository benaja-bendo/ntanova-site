@use('App\Support\Demandes\Place')
@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Actions\Pages\ChangerPublication')
@php($enDesaccord = DesaccordOuvert::parmi($propositions->pluck('campus')->concat($sites)))
<x-mise-en-page titre="Publication des fiches" :retour="Place::versATraiter()">
    <h2>Horaires à publier</h2>
    @forelse ($propositions as $p)
        <article>
            <h3>{{ $p->campus->institution->name }} · {{ $p->campus->displayName() }}</h3>
            <p>{{ $p::libelle($p->shifts) }}</p>
            <p><x-ui.etat :ton="$p->pastille()">{{ DesaccordOuvert::etatPourNtanova($p, in_array($p->campus->institution_id, $enDesaccord, true)) }}</x-ui.etat></p>
            @if ($p->status === 'acceptee' && $p->campus->private_status !== 'ouvert')
                <p>Espace de l’école suspendu : la publication attend sa réouverture.</p>
            @elseif ($p->status === 'acceptee' && ($conflit = app(\App\Actions\Pages\ElementHoraires::class)->conflit($p, $p->campus)))
                <x-conflit :conflit="$conflit"/>
                <p><x-ui.bouton href="{{ route('admin.relecture') }}" second>Ouvrir la relecture</x-ui.bouton></p>
            @elseif ($p->status === 'acceptee' && in_array($p->campus->institution_id, $enDesaccord, true))
                <p><x-raison :phrase="DesaccordOuvert::MOTIF" :ecole="$p->campus->institution_id"/></p>
            @elseif ($p->status === 'acceptee')
                <x-publier-horaires :item="$p"/>
            @endif
        </article>
    @empty
        <x-ui.vide>Aucune publication en attente.</x-ui.vide>
    @endforelse
    {{ $propositions->links() }}
    <h2>Visibilité des fiches</h2>
    @foreach ($sites as $site)
        <article>
            <h3>{{ $site->institution->name }} · {{ $site->displayName() }}</h3>
            @if ($site->public_number && $site->publication->value === 'publiee')
                <p><a class="lien-compte" href="{{ $site->adressePublique() }}/">Voir la fiche nº {{ $site->public_number }}</a></p>
            @elseif ($site->publication->value === 'brouillon')
                <p>Brouillon</p>
            @elseif ($site->publication->value === 'publiee')
                <p>Adresse historique à vérifier</p>
            @else
                <p>Page retirée</p>
            @endif
            <details>
                <summary>Changer la visibilité</summary>
                @php($rouvrir = $site->publication->value === 'retiree')
                @if ($rouvrir && in_array($site->institution_id, $enDesaccord, true))
                <p><x-raison :phrase="DesaccordOuvert::MOTIF" :ecole="$site->institution_id"/></p>
                @else
                <p>Les accès privés resteront inchangés.</p>
                @if (! $rouvrir && isset($fermees[$site->id]))<p data-fermees="{{ $fermees[$site->id]['nombre'] }}">{{ ChangerPublication::annonce($fermees[$site->id]) }}</p>@endif
                <form method="post" action="{{ route($rouvrir ? 'admin.publication.reprendre' : 'admin.publication.retirer', $site) }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ $site->page_version }}">
                    <label>Motif privé <textarea name="motif" maxlength="500" required></textarea></label>
                    <button class="secondaire">{{ $rouvrir ? 'Reprendre en brouillon' : 'Retirer la page' }}</button>
                </form>
                @endif
            </details>
        </article>
    @endforeach
    {{ $sites->links() }}
</x-mise-en-page>
