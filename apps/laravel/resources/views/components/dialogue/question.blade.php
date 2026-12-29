@use('App\Models\SchoolEnquiry')
@props(['message', 'retour', 'bloque' => false, 'erreur' => null, 'brouillon' => ''])
{{-- Une question et ses suites, dans la conversation d'une école : le motif en tête, puis les bulles. --}}
@php
    $fil = collect([['visiteur', $message->question, $message->consented_at]])
        ->when($message->answered_at, fn ($f) => $f->push(['ecole', $message->answer, $message->answered_at]))
        ->concat($message->messages->map(fn ($suivi) => [$suivi->sender_side, $suivi->body, $suivi->created_at]));
    $jour = fn ($date) => $date->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY');
    $champ = 'precision-'.$message->id;
@endphp
<article class="conv-question" id="question-{{ $message->id }}">
    <p class="conv-motif">
        <strong>{{ SchoolEnquiry::SUJETS[$message->topic] }}</strong>
        @if ($message->context_label)
            <span>{{ ['groupe' => 'Groupe demandé', 'classe' => 'Classe demandée'][$message->context_kind] ?? 'Formation demandée' }}&nbsp;: <strong>{{ $message->context_label }}</strong>@if (! empty($message->context_snapshot['horaire'])) · {{ $message->context_snapshot['horaire'] }}@endif</span>
        @endif
    </p>
    @if (! empty($retour['alerte']))
        <x-ui.message role="status">{{ $retour['alerte'] }}</x-ui.message>
    @endif

    <ol class="fil-messages" aria-label="Conversation">
        @foreach ($fil as [$cote, $texte, $date])
            <li @class(['message-fil', 'message-fil-moi' => $cote !== 'ecole'])>
                <p class="message-fil-qui">
                    <strong>{{ $cote === 'ecole' ? 'L’école' : 'Vous' }}</strong>
                    <time datetime="{{ $date->toAtomString() }}">{{ $date->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY [à] HH[ h ]mm') }}</time>
                </p>
                <p class="whitespace-pre-line">{{ $texte }}</p>
            </li>
        @endforeach
    </ol>

    @if ($message->withdrawn_at)
        <p class="conv-statut">Question retirée le {{ $jour($message->withdrawn_at) }}. Cet échange reste dans votre compte.</p>
    @elseif ($message->closed_at)
        <p class="conv-statut">Échange clos le {{ $jour($message->closed_at) }}. Cet échange reste dans votre compte.</p>
    @elseif ($message->peutSuivreVisiteur() && ! $bloque)
        <form method="post" action="{{ route('dialogue.suivre', $message) }}" class="conv-saisie" autocomplete="off" data-connecte>
            @csrf
            <label for="{{ $champ }}">Poser une autre question</label>
            <textarea id="{{ $champ }}" name="precision" rows="2" required maxlength="800" aria-describedby="aide-{{ $champ }} erreur-{{ $champ }}"
                @if ($erreur) aria-invalid="true" @endif>{{ $brouillon }}</textarea>
            <button type="submit">Envoyer</button>
            <p id="aide-{{ $champ }}" class="indication">800 caractères maximum. Évitez les noms, coordonnées et détails personnels.</p>
            <div id="erreur-{{ $champ }}">
                @if ($erreur)<p class="erreur" role="alert">{{ $erreur }}</p>@endif
            </div>
        </form>
    @elseif (! $message->answered_at)
        <p class="conv-statut">En attente de réponse</p>
    @elseif ($message->nombreSuivis() >= SchoolEnquiry::MAX_SUIVIS)
        <p class="conv-statut">Limite d’échanges atteinte pour ce fil.</p>
    @elseif (! $bloque)
        <p class="conv-statut">Question envoyée · en attente de la réponse de l’établissement.</p>
    @endif

    <div class="conv-gestes">
        @if (! empty($retour['url']))
            <a class="lien-compte" href="{{ $retour['url'] }}">{{ $retour['libelle_lien'] }}</a>
        @endif
        @if ($message->peutSuivreVisiteur() && ! $bloque)
            <form method="post" action="{{ route('dialogue.clore', $message) }}">
                @csrf
                <button type="submit" class="conv-geste">Cela répond à ma question · Clore l’échange</button>
            </form>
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
    </div>
</article>
