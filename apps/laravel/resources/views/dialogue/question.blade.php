<x-mise-en-page :titre="\App\Models\SchoolEnquiry::SUJETS[$message->topic]" :ecole="$mandat->institution ?? null">
    @isset ($mandat)
        <x-contexte :mandat="$mandat"/>
    @endisset
    <a class="lien-compte" href="{{ isset($mandat) ? route('ecole.dialogue.index', $mandat) : route('dialogue.index') }}">
        {{ isset($mandat) ? 'Questions des visiteurs' : 'Mes messages aux écoles' }}
    </a>
    <p><strong>{{ $message->destination }}</strong></p>
    <article class="dossier">
        <h2 class="mt-0">{{ isset($mandat) ? 'Question du visiteur' : 'Votre question' }}</h2>
        <p class="indication"><time datetime="{{ $message->consented_at->toAtomString() }}">{{ $message->consented_at->copy()->timezone('Africa/Brazzaville')->translatedFormat('j F Y · H:i') }}</time></p>
        <p class="whitespace-pre-line">{{ $message->question }}</p>
    </article>
    @if ($message->answered_at)
        <article class="dossier">
            <h2 class="mt-0">Réponse de la direction</h2>
            <p class="indication"><time datetime="{{ $message->answered_at->toAtomString() }}">{{ $message->answered_at->copy()->timezone('Africa/Brazzaville')->translatedFormat('j F Y · H:i') }}</time></p>
            <p class="whitespace-pre-line">{{ $message->answer }}</p>
        </article>
    @elseif (isset($mandat))
        <form method="post" action="{{ route('ecole.dialogue.repondre', [$mandat, $message]) }}" autocomplete="off">
            @csrf
            <label for="reponse">Votre réponse</label>
            <p id="aide-reponse" class="indication">1 200 caractères maximum. Ne donnez pas de coordonnées privées.</p>
            <textarea id="reponse" name="reponse" rows="5" required maxlength="1200" aria-describedby="aide-reponse erreur-reponse"
                @isset($erreur) aria-invalid="true" @endisset>{{ $reponse ?? '' }}</textarea>
            <div id="erreur-reponse">
                @isset($erreur)
                    <p class="erreur" role="alert">{{ $erreur }}</p>
                @endisset
            </div>
            <p>Votre réponse apparaîtra dans le compte du visiteur. Une fois envoyée, elle ne pourra plus être modifiée.</p>
            <button type="submit">Envoyer la réponse</button>
        </form>
    @elseif (!$message->withdrawn_at)
        <p>En attente de réponse</p>
    @endif
    @unless (isset($mandat))
        @if ($message->withdrawn_at)
            <p>Question retirée le {{ $message->withdrawn_at->copy()->timezone('Africa/Brazzaville')->translatedFormat('j F Y') }}. Cet échange reste dans votre compte.</p>
        @else
            <details>
                <summary>Retirer la question</summary>
                <p>La direction ne pourra plus ouvrir cet échange. Elle a pu le lire auparavant. Vous le garderez dans votre compte.</p>
                <form method="post" action="{{ route('dialogue.retirer', $message) }}">
                    @csrf
                    <button type="submit" value="retirer">Confirmer le retrait</button>
                </form>
            </details>
        @endif
    @endunless
</x-mise-en-page>
