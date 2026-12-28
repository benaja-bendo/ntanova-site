@php($envoi = App\Support\Demonstration::courrielsPartent())
<x-acces titre="Confirmez votre adresse e-mail" :saisie="false">
    @if (! $envoi)
        <p class="acces-note">Ce site n’envoie aucun e-mail pour le moment : ce compte reste en attente. Pour essayer la suite, connectez-vous avec un compte d’essai déjà confirmé.</p>
    @elseif ($question)
        <p>Un e-mail de confirmation vous a été envoyé. Ouvrez le lien reçu : vous retrouverez ensuite votre question pour <strong>{{ $question['ecole'] }}</strong>.</p>
        <p>Le lien s’ouvre ailleurs ? Confirmez là-bas, puis revenez ici et rechargez la page.</p>
    @else
        <p>Un e-mail de confirmation vous a été envoyé. Ouvrez le lien qu’il contient pour utiliser votre compte.</p>
    @endif
    @if ($envoi)
        <form method="POST" action="{{ route('verification.send') }}">
            @csrf
            <button type="submit" class="bouton">Renvoyer l’e-mail</button>
        </form>
    @endif
    <form method="POST" action="{{ route('logout') }}">
        @csrf
        <button type="submit" class="bouton secondaire">Se déconnecter</button>
    </form>
    <x-acces.courrier-local/>
    <p class="acces-suite"><a href="{{ route('aide.index') }}">Je n’arrive pas à confirmer mon compte</a></p>
</x-acces>
