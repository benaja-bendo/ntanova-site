@use('App\Models\SchoolEnquiry')
@use('App\Support\AdressesEcole')
@use('App\Support\RetourQuestion')
@props(['fil', 'mandat', 'liens' => [], 'pretes' => [], 'erreur' => null, 'reponse' => '', 'choisie' => null])
{{-- L'école répond, elle n'écrit pas la première. La plus ancienne question en attente passe d'abord. --}}
@php
    $attendent = $fil->filter(fn (SchoolEnquiry $q) => $q->peutRepondreEcole())
        ->sortBy(fn (SchoolEnquiry $q) => $q->dateDernierMessage()->getTimestamp())->values();
    $cible = $attendent->firstWhere('id', $choisie) ?? $attendent->first();
    $close = $fil->every(fn (SchoolEnquiry $q) => $q->estClos());
    // Court, pour tenir au téléphone : l'heure aujourd'hui, le jour sinon.
    $quand = function (SchoolEnquiry $q) {
        $date = $q->dateDernierMessage()->copy()->timezone('Africa/Brazzaville');

        return $date->isToday() ? $date->isoFormat('HH[ h ]mm') : $date->isoFormat('D MMM');
    };
    $nom = fn (SchoolEnquiry $q) => SchoolEnquiry::SUJETS[$q->topic].($q->context_label ? ' · '.$q->context_label : '').' · '.$quand($q);
@endphp
<div class="conv-pied">
    @if ($close)
        <p class="conv-clos"><x-public.icone nom="acces"/><strong>Conversation terminée</strong></p>
    @elseif ($cible)
        <form method="post" action="{{ AdressesEcole::questionRepondre($mandat, $fil->last()) }}" class="conv-saisie" autocomplete="off" data-connecte data-sans-mention>
            @csrf
            @if ($attendent->count() > 1)
                <p class="conv-choix">
                    <label for="question">Répondre à</label>
                    <select id="question" name="question">
                        @foreach ($attendent as $question)
                            <option value="{{ $question->id }}" @selected($question->id === $cible->id)>{{ $nom($question) }}</option>
                        @endforeach
                    </select>
                </p>
            @else
                <input type="hidden" name="question" value="{{ $cible->id }}">
            @endif
            @foreach ($attendent as $question)
                @if (! empty($pretes[$question->id]))
                    <div class="conv-pretes" data-pour="{{ $question->id }}" role="group" aria-label="Réponses tirées de votre page" @if ($question->id !== $cible->id) hidden @endif>
                        @foreach ($pretes[$question->id] as $prete)
                            <button type="button" data-inserer="{{ $prete['texte'] }}">+ {{ $prete['libelle'] }}</button>
                        @endforeach
                    </div>
                @endif
            @endforeach
            <label for="reponse" class="sr-only">Votre réponse</label>
            <textarea id="reponse" name="reponse" rows="1" required maxlength="1200" placeholder="Votre réponse" aria-describedby="erreur-reponse"
                @if ($erreur) aria-invalid="true" autofocus @endif>{{ $reponse }}</textarea>
            <button type="submit"><x-public.icone nom="fleche"/><span>Envoyer</span></button>
            <div id="erreur-reponse">
                @if ($erreur)<p class="erreur" role="alert">{{ $erreur }}</p>@endif
            </div>
        </form>
    @elseif ($fil->reject(fn (SchoolEnquiry $q) => $q->estClos())->every(fn (SchoolEnquiry $q) => $q->nombreSuivis() >= SchoolEnquiry::MAX_SUIVIS))
        <p class="conv-ferme">Cet échange a atteint sa longueur maximale.</p>
    @else
        <p class="conv-ferme">Répondu. Vous pourrez écrire à nouveau quand la personne relancera.</p>
    @endif
    @if ($liens !== [])
        <p class="corriger-page">
            @foreach ($liens as $lien)
                <a href="{{ RetourQuestion::garder($lien['url'], $cible ?? $fil->last()) }}">{{ $lien['geste'] }} « {{ $lien['libelle'] }} »</a>
            @endforeach
        </p>
    @endif
</div>
