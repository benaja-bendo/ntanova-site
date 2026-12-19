<x-mise-en-page titre="Suivi familial">
    <p><a href="{{ route('ecole.choisir',$lien->campus->institution) }}">Changer de fonction ou d’enfant</a></p>
    <x-essai-scolaire/>
    <p>Représentant · {{ $lien->campus->institution->name }} · {{ $lien->campus->displayName() }}</p>
    <h2>{{ $lien->inscription->dossier->alias }}</h2>
    <p>{{ $lien->school_year }} · {{ $lien->reference }}</p>
    @include('famille.perimetre',['autorisation'=>$lien->autorisationFamiliale])
    <h2>Notifications simulées</h2>
    <p>Ces avis restent dans votre espace. Chaque ouverture vérifie vos droits actuels pour cet enfant.</p>
    @forelse ($avis as $message)
        <a class="choix" href="{{ $message['url'] }}"><strong>{{ $message['titre'] }}</strong><span>{{ $message['detail'] }}</span></a>
    @empty
        <p>Aucune information disponible.</p>
    @endforelse
    <p><a href="{{ route('famille.demandes') }}">Suivre mes demandes et mes accès</a></p>
</x-mise-en-page>
