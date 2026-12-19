<x-mise-en-page titre="Confirmez votre adresse e-mail">
    <p>Un e-mail de confirmation vous a été envoyé. Ouvrez le lien qu’il contient pour utiliser votre compte.</p>
    <form method="POST" action="{{ route('verification.send') }}">
        @csrf
        <button type="submit">Renvoyer l’e-mail</button>
    </form>
    <form method="POST" action="{{ route('logout') }}">
        @csrf
        <button type="submit">Se déconnecter</button>
    </form>
</x-mise-en-page>
