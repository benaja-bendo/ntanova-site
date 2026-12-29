@use('App\Models\SchoolEnquiry')
@use('App\Support\AdressesEcole')
@use('App\Support\RetourQuestion')
@props(['fil', 'mandat', 'liens' => [], 'erreur' => null, 'reponse' => '', 'choisie' => null])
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
        <p class="conv-clos"><x-public.icone nom="acces"/><strong>Conversation terminée</strong> <span>La personne peut vous écrire de nouveau.</span></p>
    @elseif ($cible)
        <form method="post" action="{{ AdressesEcole::questionRepondre($mandat, $fil->last()) }}" class="conv-saisie" autocomplete="off" data-connecte>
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
            <label for="reponse" class="sr-only">Votre réponse</label>
            <textarea id="reponse" name="reponse" rows="1" required maxlength="1200" placeholder="Votre réponse" aria-describedby="aide-reponse erreur-reponse"
                @if ($erreur) aria-invalid="true" autofocus @endif>{{ $reponse }}</textarea>
            <button type="submit"><x-public.icone nom="fleche"/><span>Envoyer</span></button>
            <div id="erreur-reponse">
                @if ($erreur)<p class="erreur" role="alert">{{ $erreur }}</p>@endif
            </div>
            <p id="aide-reponse" class="conv-aide">La personne la lira dans son compte. Une fois envoyée, elle ne se modifie plus.</p>
        </form>
    @elseif ($fil->reject(fn (SchoolEnquiry $q) => $q->estClos())->every(fn (SchoolEnquiry $q) => $q->nombreSuivis() >= SchoolEnquiry::MAX_SUIVIS))
        <p class="conv-ferme">Cet échange a atteint sa longueur maximale.</p>
    @else
        <p class="conv-ferme">Vous avez répondu. Si la personne écrit de nouveau, sa question reviendra en haut de votre liste.</p>
    @endif
    @if ($liens !== [])
        <p class="corriger-page">La réponse manque sur votre page&nbsp;?
            @foreach ($liens as $lien)
                <a href="{{ RetourQuestion::garder($lien['url'], $cible ?? $fil->last()) }}">{{ $lien['geste'] }} « {{ $lien['libelle'] }} »</a>
            @endforeach
        </p>
    @endif
</div>
