<x-acces titre="Créer un compte" :saisie="false" :intro="$question || $demande ? null : 'Un seul compte pour vos questions, vos demandes et vos écoles.'">
    @if ($question)
        <x-question-en-cours :question="$question"/>
    @elseif ($demande)
        <x-acces.representation :ecole="$demande['ecole']"/>
    @endif
    @if (App\Support\Demonstration::active())
        <p class="acces-note"><strong>Démonstration</strong> · Utilisez uniquement des informations fictives : un nom inventé et une adresse en <strong>@exemple.test</strong>.@unless (App\Support\Demonstration::courrielsPartent()) Ce site d’essai n’envoie aucun e-mail : un nouveau compte y restera en attente de confirmation.@endunless</p>
    @endif
    @if (App\Actions\Fortify\CompteGoogle::inscription() || config('espaces.demonstration'))
        <x-acces.google/>
    @endif
    <form method="POST" action="{{ route('register.store') }}" data-sans-garde>
        @csrf
        <x-acces.champ nom="name" libelle="Nom" :valeur="old('name')" autofocus autocomplete="name"/>
        <x-acces.champ nom="email" libelle="Adresse e-mail" type="email" :valeur="old('email')" autocomplete="username"/>
        <x-acces.champ nom="password" libelle="Mot de passe" type="password" autocomplete="new-password"/>
        <x-acces.champ nom="password_confirmation" libelle="Confirmer le mot de passe" type="password" autocomplete="new-password"/>
        <button type="submit" class="bouton" data-patience="Création en cours…">Créer mon compte</button>
    </form>
    <p class="acces-suite"><a href="{{ route('login') }}">J’ai déjà un compte</a></p>
    @if ($question)<p class="acces-suite"><a href="{{ $question['page'] }}">Revenir à la page de l’école</a></p>@endif
</x-acces>
