@use('App\Support\Enseignement')
@php
    $prepare = $mandat ? 'ecole.formations.preparer' : 'admin.formations.preparer';
    $cible = $mandat ? [$mandat,$site] : [$site];
@endphp
<x-mise-en-page titre="Formations et groupes de cours" :ecole="$mandat ? $site->institution : null">
    @if ($mandat)
        <x-contexte :mandat="$mandat"/>
    @else
        <a class="lien-compte" href="{{ route('admin.formations.index') }}">Toutes les propositions</a>
    @endif
    <p class="contexte"><strong>{{ $site->institution->name }}</strong><br>@include('formations.lieu')</p>
    <p><a href="{{ $site->adressePublique() }}/">Voir la page publique</a> · <a href="#suivi">Suivre les propositions</a></p>
    @unless ($mandat)
        <p>Choisissez ce qui manque ou ce qui a changé. La demande restera dans votre espace jusqu’à ce que vous ayez contacté l’établissement.</p>
    @endunless
    @if ($cycles)
        <a class="choix" href="{{ route($prepare,[...$cible,'creer']) }}">
            <strong>{{ $mandat ? 'Ajouter une formation' : 'Demander une formation manquante' }}</strong>
            <span>Sur ce site uniquement</span>
        </a>
    @else
        <p class="attention">Les niveaux proposés sur ce site restent à confirmer avant l’ajout d’une formation.</p>
    @endif
    <h2>Catalogue actuel</h2>
    @forelse ($formations as $formation)
        <article class="dossier">
            <h3 class="mt-0">{{ $formation->title }}</h3>
            <p>{{ implode(' · ',[Enseignement::CYCLES[$formation->cycle], ...Enseignement::details($formation)]) }}</p>
            <p><a href="{{ route($prepare,[...$cible,'corriger',$formation]) }}">{{ $mandat ? 'Corriger la formation' : 'Faire préciser la formation' }}</a></p>
            @foreach ($formation->sessions as $groupe)
                <section>
                    <h4>{{ $groupe['title'] }}</h4>
                    @include('formations.seance')
                    <p><a href="{{ route($prepare,[...$cible,'modifier_groupe',$formation,$groupe['code']]) }}">{{ $mandat ? 'Modifier le groupe' : 'Faire préciser les séances' }}</a></p>
                    <p><a href="{{ route($prepare,[...$cible,'retirer_groupe',$formation,$groupe['code']]) }}">{{ $mandat ? 'Retirer le groupe' : 'Vérifier le retrait du groupe' }}</a></p>
                </section>
            @endforeach
            <p><a href="{{ route($prepare,[...$cible,'ajouter_groupe',$formation]) }}">{{ $mandat ? 'Ajouter un groupe' : 'Demander les horaires d’un groupe' }}</a></p>
            <details>
                <summary>Autres actions</summary>
                <p><a href="{{ $site->adressePublique() }}/?formation={{ $formation->public_code }}">Ouvrir cette formation sur la page publique</a></p>
                <p><a href="{{ route($prepare,[...$cible,'retirer',$formation]) }}">{{ $mandat ? 'Retirer la formation' : 'Vérifier le retrait de cette formation' }}</a></p>
            </details>
        </article>
    @empty
        <p>Aucune formation affichée sur ce site pour le moment.</p>
    @endforelse
    {{ $formations->links() }}
    <h2 id="suivi">Suivi des propositions</h2>
    @forelse ($propositions as $item)
        @include('formations.suivi')
    @empty
        <p>Aucune proposition pour le moment.</p>
    @endforelse
    {{ $propositions->fragment('suivi')->links() }}
    @if ($mandat)
        <a class="lien-compte" href="{{ route('ecole.espace',$mandat) }}">Mon espace école</a>
    @endif
</x-mise-en-page>
