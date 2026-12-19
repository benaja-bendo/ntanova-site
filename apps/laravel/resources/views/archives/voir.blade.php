<x-mise-en-page titre="Mes archives">
    <p><a href="{{ route('ecole.choisir',$ecole) }}">Changer de fonction</a></p>
    <x-essai-scolaire/>
    <h2>{{ $ecole->name }}</h2>
    <p>Ancien étudiant · Seuls les documents que l’école vous a réservés sont disponibles.</p>
    @foreach ($archives as $acces)
        <article class="dossier">
            <h3>{{ $acces->document->title }}</h3>
            <p>{{ $acces->inscription->campus->displayName() }} · {{ $acces->inscription->school_year }}</p>
            <p>À télécharger avant le {{ $acces->expires_at->copy()->timezone('Africa/Brazzaville')->translatedFormat('j F Y') }}.</p>
            <a class="choix" href="{{ route('archives.document',$acces) }}">Télécharger ce document</a>
            @if ($acces->attente)
                <p>Votre demande de correction est en cours.</p>
            @else
                <details>
                    <summary>Demander une correction</summary>
                    <form method="post" action="{{ route('archives.demander',$acces) }}">
                        @csrf
                        <label>Élément à vérifier sur ce spécimen <textarea name="motif" maxlength="300" required></textarea></label>
                        <button>Envoyer à l’école</button>
                    </form>
                </details>
            @endif
        </article>
    @endforeach
    <p><a href="{{ route('archives.suivi') }}">Corrections de mes archives</a></p>
</x-mise-en-page>
