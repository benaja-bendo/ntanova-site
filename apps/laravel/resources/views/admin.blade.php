<x-mise-en-page titre="Administration">
    <nav aria-label="Actions autorisées">
        @if (auth()->user()->peutEnInterne('relire'))
            <p><a href="{{ route('admin.relecture') }}">Relire les horaires</a></p>
        @endif
        @if (auth()->user()->peutEnInterne('acces'))
            <p><a href="{{ route('admin.roles') }}">Accès de l’équipe NTanova</a></p>
            <p><a href="{{ route('admin.invitations.index') }}">Invitations des écoles</a></p>
        @endif
        <p><a href="{{ route('mon-compte') }}">Mon compte</a></p>
    </nav>
</x-mise-en-page>
