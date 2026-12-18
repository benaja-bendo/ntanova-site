<x-layouts.espace titre="Mes accès">
    <x-slot:entete>
        <form method="post" action="{{ route('deconnexion') }}">
            @csrf
            <button type="submit" class="espace-lien">Se déconnecter</button>
        </form>
    </x-slot:entete>

    <h1>Mes accès</h1>
    <p>Ce que la base dit aujourd’hui de {{ $identite->nomAffiche() }}. Chaque geste reste vérifié par la base au moment où il est fait.</p>

    <dl class="espace-fiche">
        <dt>Administration</dt>
        <dd>
            @if ($acces->administrationOuverte)
                Ouverte
            @elseif ($acces->administrateur && $acces->secondFacteurExigePourLAdministration)
                Fermée tant que le code de vérification n’est pas saisi
            @elseif ($acces->administrateur)
                Fermée
            @else
                Aucune
            @endif
        </dd>
        <dt>Relais</dt>
        <dd>{{ $acces->relaisActif ? 'Relais actif' : 'Pas relais actif' }}</dd>
        <dt>Mandats d’école</dt>
        <dd>
            @if ($acces->mandats === [])
                Aucun
            @else
                <ul class="espace-liste">
                    @foreach ($acces->mandats as $mandat)
                        <li>
                            {{ $mandat->ecole }}{{ $mandat->site !== null ? ' · '.$mandat->site : ' · tout l’établissement' }} :
                            {{ $mandat->libelleDuRole() }}{{ $mandat->numeroPublic ? ', avec le numéro public du site' : '' }}@if ($mandat->statut !== 'actif') ({{ $mandat->statut }})@endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </dd>
    </dl>
    @if (config('ntanova.comptes.pilote') === 'laravel' && array_filter($acces->mandats, fn ($m) => $m->statut === 'actif') !== [])
        <p><a href="{{ route('horaires') }}">Proposer un changement d’horaires</a></p>
    @endif
    @if ($acces->administrateur && ! $acces->administrationOuverte && $identite->aUnSecondFacteur())
        <p><a href="{{ route('connexion.code') }}">Saisir mon code de vérification</a></p>
    @endif
    <p><a href="{{ route('compte') }}">Retour à mon compte</a></p>
</x-layouts.espace>
