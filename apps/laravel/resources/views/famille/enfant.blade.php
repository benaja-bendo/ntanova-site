<x-mise-en-page titre="Suivi familial" :ecole="$lien->campus->institution">
    <x-changer-ecole :ecole="$lien->campus->institution"/>
    <x-essai-scolaire/>
    <p>Représentant · {{ $lien->campus->institution->name }} · {{ $lien->campus->displayName() }}</p>
    <h2>{{ $lien->inscription->dossier->alias }}</h2>
    <p>{{ $lien->school_year }} · {{ $lien->reference }}</p>
    @include('scolarite.changement')
    @include('famille.perimetre',['autorisation'=>$lien->autorisationFamiliale])
    <h2>Nouvelles</h2>
    @forelse ($avis as $message)
        <x-ui.ligne href="{{ $message['url'] }}"><strong>{{ $message['titre'] }}</strong><span>{{ $message['detail'] }}</span></x-ui.ligne>
    @empty
        <x-ui.vide>Aucune information disponible.</x-ui.vide>
    @endforelse
    <p><a class="lien-compte" href="{{ route('famille.demandes') }}">Suivre mes demandes et mes accès</a></p>
</x-mise-en-page>
