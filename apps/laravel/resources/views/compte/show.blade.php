<x-layouts.espace titre="Mon compte">
    <x-slot:entete>
        <form method="post" action="{{ route('deconnexion') }}">
            @csrf
            <button type="submit" class="espace-lien">Se déconnecter</button>
        </form>
    </x-slot:entete>

    <h1>Mon compte</h1>
    <dl class="espace-fiche">
        <dt>Connecté en tant que</dt>
        <dd>{{ $identite->nomAffiche() }}</dd>
        <dt>Adresse e-mail</dt>
        <dd>{{ $identite->courriel }}</dd>
        <dt>Vérification</dt>
        <dd>{{ $identite->viaGoogle ? ($identite->aPasseLeSecondFacteur() ? 'Google et code à usage unique' : 'Google') : $identite->niveau->libelle() }}</dd>
    </dl>
    @if ($identite->aUnSecondFacteur() && ! $identite->aPasseLeSecondFacteur())
        <p><a href="{{ route('connexion.code') }}">Saisir mon code de vérification</a></p>
    @endif
    <p><a href="{{ route('compte.acces') }}">Ce que la base dit de mes accès</a></p>
    @if (config('ntanova.comptes.pilote') === 'laravel')
        <p><a href="{{ route('invitations') }}">Invitations d’école reçues</a></p>
        <p><a href="{{ route('appareils') }}">Gérer mes appareils de vérification</a></p>
    @endif
</x-layouts.espace>
