<x-mise-en-page titre="Mon inscription">
    <p><a href="{{ route('ecole.choisir',$lien->campus->institution) }}">Changer de fonction</a></p>
    <x-essai-scolaire/>
    <p>Étudiant · {{ $lien->campus->institution->name }} · {{ $lien->campus->displayName() }}</p>
    <h2>{{ $lien->inscription->dossier->alias }}</h2>
    <p>{{ $lien->inscription->groupe->libelle() }}</p>
    <h2>Mes documents</h2>
    @forelse ($documents as $document)
        <a class="choix" href="{{ route('scolarite.document',[$lien,$document]) }}"><strong>{{ $document->title }}</strong><span>Télécharger le spécimen texte</span></a>
    @empty
        <p>Aucun document validé pour le moment.</p>
    @endforelse
    <p><a href="{{ route('scolarite.demandes') }}">Suivre mes demandes et mes accès</a></p>
</x-mise-en-page>
