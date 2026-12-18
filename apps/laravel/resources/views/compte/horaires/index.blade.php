<x-layouts.espace titre="Horaires de vos sites">
    <x-slot:entete>
        <form method="post" action="{{ route('deconnexion') }}">
            @csrf
            <button type="submit" class="espace-lien">Se déconnecter</button>
        </form>
    </x-slot:entete>

    <h1>Horaires de vos sites</h1>
    @if ($errors->any())
        <p class="espace-erreur" role="alert">{{ $errors->first() }}</p>
    @endif

    @if ($sites === [])
        <p>Aucun site à corriger pour le moment.</p>
        <p class="espace-note">Il faut un accès actif à un établissement ou à l’un de ses sites. Vos invitations se trouvent dans Mon compte.</p>
    @else
        <p>Choisissez le site dont vous voulez corriger les horaires. NTanova relit chaque proposition avant de changer la fiche.</p>
        <ul class="espace-sites">
            @foreach ($sites as $site)
                <li>
                    <a href="{{ route('horaires.site', ['site' => $site->site]) }}">{{ $site->ecole }} · {{ $site->nom }}</a>
                    @if (! $site->publie)
                        <span class="espace-note">(fiche pas encore publiée)</span>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
    <p><a href="{{ route('compte.acces') }}">Mes accès</a></p>
    <p><a href="{{ route('compte') }}">Retour à mon compte</a></p>
</x-layouts.espace>
