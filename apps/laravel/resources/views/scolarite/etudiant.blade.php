<x-mise-en-page titre="Mon inscription" :ecole="$lien->campus->institution">
    <x-changer-ecole :ecole="$lien->campus->institution"/>
    <x-essai-scolaire/>
    <p>Étudiant · {{ $lien->campus->institution->name }} · {{ $lien->campus->displayName() }}</p>
    <h2>{{ $lien->inscription->dossier->alias }}</h2>
    <p>{{ $lien->inscription->groupe->libelle() }}</p>
    @include('scolarite.changement')
    @if ($matieres->isNotEmpty())
        <h2>Mes cours</h2>
        <ul>@foreach ($matieres as $matiere)<li>{{ $matiere }}</li>@endforeach</ul>
    @endif
    @if ($resultats->isNotEmpty())
        <h2>Mes résultats</h2>
        @include('scolarite.notes',['inscription'=>$lien->inscription])
    @endif
    <h2>Mes documents</h2>
    @forelse ($documents as $document)
        <x-ui.ligne href="{{ route('scolarite.document',[$lien,$document]) }}"><strong>{{ $document->title }}</strong><span>Télécharger le spécimen texte</span></x-ui.ligne>
    @empty
        <x-ui.vide>Aucun document validé pour le moment.</x-ui.vide>
    @endforelse
    <p><a class="lien-compte" href="{{ route('scolarite.demandes') }}">Suivre mes demandes et mes accès</a></p>
</x-mise-en-page>
