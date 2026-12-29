@use('App\Models\SchoolEnquiry')
@php
    $ouverte = $fil !== null;
    $tete = $ouverte ? $fil->last() : null;
    [$ecoleNom, $ecoleLieu] = $tete ? SchoolEnquiry::nomEtLieu($tete->destination) : [null, null];
    $close = $ouverte && $fil->every(fn ($q) => $q->estClos());
    $derniereCloture = $close ? $fil->whereNotNull('closed_at')->sortBy('closed_at')->last() : null;
    $closePar = $derniereCloture === null ? null : ($derniereCloture->closed_by === $derniereCloture->user_id ? 'Par vous' : 'Par l’école')
        .', le '.$derniereCloture->closed_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY').'.';
@endphp
<x-mise-en-page :titre="$ecoleNom ?? 'Messages'" :retour="$ouverte ? ['adresse' => route('dialogue.index'), 'libelle' => 'Messages'] : null">
    {{-- Au téléphone, la conversation ouverte porte elle-même son titre : le nom de l'école. --}}
    <x-slot:entete>
        <h1 @class(['messagerie-titre', 'messagerie-titre-repli' => $ouverte])>Messages</h1>
    </x-slot:entete>

    @if ($conversations->isEmpty())
        <div class="messagerie-vide">
            <span class="messagerie-vide-image"><x-public.icone nom="message"/></span>
            <h2>Aucun message pour le moment</h2>
            <p>Posez une question à une école depuis sa page, avec le bouton « Poser une question à l’école ».</p>
            <a class="bouton" href="{{ route('annuaire') }}/"><x-public.icone nom="recherche"/>Démarrer une conversation</a>
        </div>
    @else
        <div @class(['messagerie', 'messagerie-ouverte' => $ouverte])>
            <nav class="conv-liste" aria-label="Conversations">
                <ul>
                    @foreach ($conversations as $conversation)
                        <x-dialogue.conversation :questions="$conversation" :ouverte="$tete?->campus_id === $conversation->first()->campus_id"/>
                    @endforeach
                </ul>
                <a class="conv-nouvelle" href="{{ route('annuaire') }}/"><x-public.icone nom="crayon"/>Écrire à une autre école</a>
            </nav>

            @if ($ouverte)
                <section @class(['conv-fil', 'conv-fil-clos' => $close]) aria-labelledby="titre-conversation">
                    <header class="conv-tete">
                        <span class="conv-rond" aria-hidden="true">{{ Str::upper(Str::substr($ecoleNom, 0, 1)) }}</span>
                        <div>
                            <h2 id="titre-conversation">{{ $ecoleNom }}</h2>
                            @if ($ecoleLieu)<p>{{ $ecoleLieu }}</p>@endif
                        </div>
                        <details class="conv-menu">
                            <summary aria-label="Options de la conversation"><x-public.icone nom="options"/></summary>
                            <div>
                                @if ($page)<a href="{{ $page }}/"><x-public.icone nom="ecole"/>Voir la page de l’école</a>@endif
                                <a href="{{ $contact }}"><x-public.icone nom="alerte"/>Signaler un problème</a>
                                @if (! $close)
                                    <details class="conv-clore">
                                        <summary><x-public.icone nom="acces"/>Clore la conversation</summary>
                                        <p>L’école ne pourra plus répondre aux questions déjà envoyées. Vous pourrez lui écrire de nouveau.</p>
                                        <form method="post" action="{{ route('dialogue.clore', $tete) }}">
                                            @csrf
                                            <button type="submit">Oui, clore</button>
                                        </form>
                                    </details>
                                @endif
                            </div>
                        </details>
                    </header>

                    {{-- Le défilement s'ouvre sur la dernière parole, sans script. --}}
                    <div class="conv-defile" tabindex="0">
                        <x-dialogue.fil :questions="$fil" :retours="$retours" :nouveau="$nouveau"/>
                    </div>

                    <x-dialogue.saisie :ancre="$tete" :envoi="$envoi" :cible="$cible" :sans-reponse="$sansReponse" :bloque="$bloqueDialogue"
                        :erreur="$erreur" :sujet="$sujet" :texte="$texte" :clos="$close ? ($closePar ?? '') : null"/>
                </section>
            @else
                <div class="conv-aucune">
                    <span class="messagerie-vide-image"><x-public.icone nom="message"/></span>
                    <p>Choisissez une conversation.</p>
                </div>
            @endif
        </div>
    @endif
</x-mise-en-page>
