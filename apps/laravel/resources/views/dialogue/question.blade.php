@use('App\Models\SchoolEnquiry')
@use('App\Support\AdressesEcole')
@php
    $ecole = isset($mandat);
    $sujet = SchoolEnquiry::SUJETS[$message->topic];
    $titre = $ecole ? ($message->context_label ? 'Question : '.$message->context_label : 'Question sur votre école') : $sujet;
    // Chacun lit ses propres messages à droite, comme dans une conversation.
    $fil = collect([['visiteur', $message->question, $message->consented_at]])
        ->when($message->answered_at, fn ($f) => $f->push(['ecole', $message->answer, $message->answered_at]))
        ->concat($message->messages->map(fn ($suivi) => [$suivi->sender_side, $suivi->body, $suivi->created_at]));
    $jour = fn ($date) => $date->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY');
@endphp
<x-mise-en-page :mandat="$mandat ?? null" :titre="$titre" :ecole="$mandat->institution ?? null">
    @if ($ecole)
        <p><a class="lien-compte" href="{{ AdressesEcole::questions($mandat) }}">Toutes les questions</a></p>
    @else
        <nav class="fil-ariane" aria-label="Fil d’Ariane">
            <a href="{{ route('mon-compte') }}">Mon compte</a>
            <span aria-hidden="true">›</span>
            <a href="{{ route('dialogue.index') }}">Mes messages aux écoles</a>
            <span aria-hidden="true">›</span>
            <span aria-current="page">{{ $sujet }}</span>
        </nav>
    @endif
    <p class="objet-fil">
        @if (! $ecole || ! $mandat->campus_id)<strong>{{ $message->destination }}</strong>@endif
        @if ($message->context_label)
            <span>
                {{ ['groupe' => 'Groupe demandé', 'classe' => 'Classe demandée'][$message->context_kind] ?? 'Formation demandée' }}&nbsp;: <strong>{{ $message->context_label }}</strong>@if (! empty($message->context_snapshot['horaire'])) · {{ $message->context_snapshot['horaire'] }}@endif
            </span>
        @endif
        @if ($ecole)<span>Sujet&nbsp;: {{ $sujet }}</span>@endif
    </p>
    @if (! empty($retourPage['alerte']))
        <x-ui.message role="status">{{ $retourPage['alerte'] }}</x-ui.message>
    @endif

    <ol class="fil-messages" aria-label="Conversation">
        @foreach ($fil as [$cote, $texte, $date])
            <li @class(['message-fil', 'message-fil-moi' => ($cote === 'ecole') === $ecole])>
                <p class="message-fil-qui">
                    <strong>{{ $cote === 'ecole' ? ($ecole ? 'Votre école' : 'L’école') : ($ecole ? 'La personne qui écrit' : 'Vous') }}</strong>
                    <time datetime="{{ $date->toAtomString() }}">{{ $date->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY [à] HH[ h ]mm') }}</time>
                </p>
                <p class="whitespace-pre-line">{{ $texte }}</p>
            </li>
        @endforeach
    </ol>

    @if ($ecole)
        @include('dialogue.repondre')
    @else
        @if ($message->withdrawn_at)
            <p>Question retirée le {{ $jour($message->withdrawn_at) }}. Cet échange reste dans votre compte.</p>
        @elseif ($message->closed_at)
            <p class="indication">Échange clos le {{ $jour($message->closed_at) }}. Cet échange reste dans votre compte.</p>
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
                <x-ui.bouton second>Cela répond à ma question · Clore l’échange</x-ui.bouton>
            </form>
        @elseif ($bloqueDialogue ?? false)
            <p class="indication">L’envoi de nouveaux messages est actuellement suspendu sur votre compte.</p>
        @elseif (! $message->answered_at)
            <p>En attente de réponse</p>
        @elseif ($message->nombreSuivis() >= SchoolEnquiry::MAX_SUIVIS)
            <p class="indication">Limite d’échanges atteinte pour ce fil.</p>
        @else
            <p class="indication">Précision transmise · en attente de la réponse de l’établissement.</p>
        @endif
        @if (! empty($retourPage['url']))
            <p><a class="lien-compte" href="{{ $retourPage['url'] }}">{{ $retourPage['libelle_lien'] }}</a></p>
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
