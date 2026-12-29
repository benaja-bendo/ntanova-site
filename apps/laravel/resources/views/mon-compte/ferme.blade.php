<x-mise-en-page titre="Votre compte est fermé">
    <p>Vous n’avez plus accès à vos écoles ni à vos messages. Votre nom et votre adresse seront effacés à partir du <strong>{{ $effacement->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}</strong>.</p>
    <h2>Vous avez changé d’avis&nbsp;?</h2>
    <p>Vous retrouverez votre nom, votre adresse et vos anciens messages. Il faudra demander un nouvel accès à chaque école.</p>
    <form method="post" action="{{ route('compte.rouvrir') }}">
        @csrf
        <button>Rouvrir mon compte</button>
    </form>
    <x-ui.sortie/>
</x-mise-en-page>
