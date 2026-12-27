<x-mise-en-page titre="Confirmez votre adresse e-mail">
    @if ($question)
        <p>Un e-mail de confirmation vous a été envoyé. Ouvrez le lien reçu : vous retrouverez ensuite votre question pour <strong>{{ $question['ecole'] }}</strong>.</p>
        <p>Le lien s’ouvre ailleurs ? Confirmez là-bas, puis revenez ici et rechargez la page.</p>
    @else
        <p>Un e-mail de confirmation vous a été envoyé. Ouvrez le lien qu’il contient pour utiliser votre compte.</p>
    @endif
    <form method="POST" action="{{ route('verification.send') }}">
        @csrf
        <button type="submit">Renvoyer l’e-mail</button>
    </form>
    <form method="POST" action="{{ route('logout') }}">
        @csrf
        <button type="submit" class="secondaire">Se déconnecter</button>
    </form>
    <p><a class="lien-compte" href="{{ route('aide.index') }}">Je n’arrive pas à confirmer mon compte</a></p>
    @if (config('espaces.simulation'))
        <p><x-ui.ligne target="_blank" rel="noopener" href="{{ route('simulation.courrier') }}">Ouvrir le courrier local <span>Simulation sur ce Mac, dans un nouvel onglet</span></x-ui.ligne></p>
    @endif
</x-mise-en-page>
