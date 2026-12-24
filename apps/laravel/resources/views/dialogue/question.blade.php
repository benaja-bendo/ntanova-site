@use('App\Support\AdressesEcole')
<x-mise-en-page :mandat="$mandat ?? null" :titre="\App\Models\SchoolEnquiry::SUJETS[$message->topic]" :ecole="$mandat->institution ?? null">
    @isset ($mandat)
        <x-contexte :mandat="$mandat"/>
        <a class="lien-compte" href="{{ AdressesEcole::questions($mandat) }}">Questions reçues</a>
    @else
        <nav class="fil-ariane" aria-label="Fil d’Ariane">
            <a href="{{ route('mon-compte') }}">Mon compte</a>
            <span aria-hidden="true">›</span>
            <a href="{{ route('dialogue.index') }}">Mes messages aux écoles</a>
            <span aria-hidden="true">›</span>
            <span aria-current="page">{{ \App\Models\SchoolEnquiry::SUJETS[$message->topic] }}</span>
        </nav>
    @endisset
    <p><strong>{{ $message->destination }}</strong></p>
    @if ($message->context_label)
        <p class="indication">
            @if ($message->context_kind === 'groupe')
                Groupe concerné (au moment de la question) :
            @elseif ($message->context_kind === 'classe')
                Classe ou cycle concerné :
            @else
                Formation concernée :
            @endif
            <strong>{{ $message->context_label }}</strong>
            @if (! empty($message->context_snapshot['horaire']))
                · {{ $message->context_snapshot['horaire'] }}
            @endif
        </p>
    @endif
    @if (! empty($retourPage))
        @if (! empty($retourPage['alerte']))
            <p class="alerte" role="status">{{ $retourPage['alerte'] }}</p>
        @endif
        @if (! empty($retourPage['url']))
            <p><a class="lien-compte" href="{{ $retourPage['url'] }}">{{ $retourPage['libelle_lien'] }}</a></p>
        @endif
    @endif

    <article class="dossier">
        <h2 class="mt-0">{{ isset($mandat) ? 'Question du visiteur' : 'Votre question' }}</h2>
        <p class="indication"><time datetime="{{ $message->consented_at->toAtomString() }}">{{ $message->consented_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY [·] HH:mm') }}</time></p>
        <p class="whitespace-pre-line">{{ $message->question }}</p>
    </article>

    @if ($message->answered_at)
        <article class="dossier">
            <h2 class="mt-0">Réponse de l’établissement</h2>
            <p class="indication"><time datetime="{{ $message->answered_at->toAtomString() }}">{{ $message->answered_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY [·] HH:mm') }}</time></p>
            <p class="whitespace-pre-line">{{ $message->answer }}</p>
        </article>
    @endif

    @foreach ($message->messages as $suivi)
        <article class="dossier">
            <h2 class="mt-0">
                @if ($suivi->sender_side === 'ecole')
                    Complément de l’établissement
                @else
                    {{ isset($mandat) ? 'Précision du visiteur' : 'Votre précision' }}
                @endif
            </h2>
            <p class="indication"><time datetime="{{ $suivi->created_at->toAtomString() }}">{{ $suivi->created_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY [·] HH:mm') }}</time></p>
            <p class="whitespace-pre-line">{{ $suivi->body }}</p>
        </article>
    @endforeach

    @if (isset($mandat))
        @if (! empty($lienMaPage))
            <article class="dossier">
                <p class="mt-0"><strong>Cette question revient souvent ?</strong> Mettez cette information à jour sur votre page publique pour ne plus avoir à la répéter.</p>
                <p><a class="action-secondaire" href="{{ $lienMaPage['url'] }}">Compléter « {{ $lienMaPage['libelle'] }} » sur Ma page</a></p>
            </article>
        @endif

        @if ($message->abuse_reported_at)
            <p class="indication">Abus signalé à NTanova le {{ $message->abuse_reported_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}. Cet échange est clos.</p>
        @elseif ($message->closed_at)
            <p class="indication">Échange clos le {{ $message->closed_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}.</p>
        @elseif ($message->peutRepondreEcole())
            <form method="post" action="{{ AdressesEcole::questionRepondre($mandat, $message) }}" autocomplete="off">
                @csrf
                <label for="reponse">{{ $message->answered_at ? 'Votre complément de réponse' : 'Votre réponse' }}</label>
                <p id="aide-reponse" class="indication">1 200 caractères maximum. Ne donnez pas de coordonnées privées.</p>
                <textarea id="reponse" name="reponse" rows="5" required maxlength="1200" aria-describedby="aide-reponse erreur-reponse"
                    @isset($erreur) aria-invalid="true" @endisset>{{ $reponse ?? '' }}</textarea>
                <div id="erreur-reponse">
                    @isset($erreur)
                        <p class="erreur" role="alert">{{ $erreur }}</p>
                    @endisset
                </div>
                <p>Votre réponse apparaîtra dans le compte du visiteur (avec une alerte neutre par courriel). Une fois envoyée, elle ne pourra plus être modifiée.</p>
                <button type="submit">Envoyer la réponse</button>
            </form>
        @elseif ($message->nombreSuivis() >= \App\Models\SchoolEnquiry::MAX_SUIVIS)
            <p class="indication">Limite d’échanges atteinte pour ce fil.</p>
        @else
            <p class="indication">En attente d’une éventuelle précision du visiteur.</p>
        @endif

        @if (! $message->estClos())
            <div class="ma-page-barre">
                <form method="post" action="{{ AdressesEcole::questionClore($mandat, $message) }}">
                    @csrf
                    <button type="submit" class="action-secondaire">Marquer l’échange comme clos</button>
                </form>
            </div>
            <details>
                <summary>Signaler un abus et clore cet échange</summary>
                <p>Utilisez cette option uniquement en cas de message abusif, insultant ou hors sujet. L’échange sera immédiatement clos et signalé à NTanova pour blocage éventuel du compte.</p>
                <form method="post" action="{{ AdressesEcole::questionSignaler($mandat, $message) }}">
                    @csrf
                    <label for="motif-abus">Motif du signalement (obligatoire)</label>
                    <textarea id="motif-abus" name="motif" rows="3" minlength="3" maxlength="240" required></textarea>
                    <button type="submit" value="retirer">Signaler l’abus et clore</button>
                </form>
            </details>
        @endif
    @else
        @if ($message->withdrawn_at)
            <p>Question retirée le {{ $message->withdrawn_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}. Cet échange reste dans votre compte.</p>
        @elseif ($message->closed_at)
            <p class="indication">Échange clos le {{ $message->closed_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}. Cet échange reste dans votre compte.</p>
        @elseif ($message->peutSuivreVisiteur() && ! ($bloqueDialogue ?? false))
            <form method="post" action="{{ route('dialogue.suivre', $message) }}" class="dossier" autocomplete="off">
                @csrf
                <label for="precision">Poser une précision de suivi</label>
                <p id="aide-precision" class="indication">800 caractères maximum. Évitez les noms, coordonnées et détails personnels.</p>
                <textarea id="precision" name="precision" rows="4" required maxlength="800" aria-describedby="aide-precision erreur-precision"
                    @isset($erreurPrecision) aria-invalid="true" @endisset>{{ $precision ?? '' }}</textarea>
                <div id="erreur-precision">
                    @isset($erreurPrecision)
                        <p class="erreur" role="alert">{{ $erreurPrecision }}</p>
                    @endisset
                </div>
                <button type="submit">Envoyer la précision</button>
            </form>
            <form method="post" action="{{ route('dialogue.clore', $message) }}">
                @csrf
                <button type="submit" class="action-secondaire">Cela répond à ma question · Clore l’échange</button>
            </form>
        @elseif ($bloqueDialogue ?? false)
            <p class="indication">L’envoi de nouveaux messages est actuellement suspendu sur votre compte.</p>
        @elseif (! $message->answered_at)
            <p>En attente de réponse</p>
        @elseif ($message->nombreSuivis() >= \App\Models\SchoolEnquiry::MAX_SUIVIS)
            <p class="indication">Limite d’échanges atteinte pour ce fil.</p>
        @else
            <p class="indication">Précision transmise · en attente de la réponse de l’établissement.</p>
        @endif

        @if (! $message->withdrawn_at)
            <details>
                <summary>Retirer la question</summary>
                <p>L’établissement ne pourra plus ouvrir cet échange. Il a pu le lire auparavant. Vous le garderez dans votre compte.</p>
                <form method="post" action="{{ route('dialogue.retirer', $message) }}">
                    @csrf
                    <button type="submit" value="retirer">Confirmer le retrait</button>
                </form>
            </details>
        @endif
    @endif
</x-mise-en-page>
