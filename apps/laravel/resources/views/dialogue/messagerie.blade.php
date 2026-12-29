@use('App\Models\SchoolEnquiry')
@php
    $ouverte = $fil !== null;
    $tete = $ouverte ? $fil->last() : null;
    [$ecoleNom, $ecoleLieu] = $tete ? SchoolEnquiry::nomEtLieu($tete->destination) : [null, null];
    $jour = fn ($date) => $date->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY');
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
                <section class="conv-fil" aria-labelledby="titre-conversation">
                    <header class="conv-tete">
                        <h2 id="titre-conversation">{{ $ecoleNom }}</h2>
                        @if ($ecoleLieu)<p>{{ $ecoleLieu }}</p>@endif
                    </header>

                    @foreach ($fil as $message)
                        <x-dialogue.question :message="$message" :retour="$retours[$message->id]" :bloque="$bloqueDialogue"
                            :erreur="$erreurSur === $message->id ? $erreurPrecision : null" :brouillon="$erreurSur === $message->id ? $precision : ''"/>
                    @endforeach

                    @if ($ecrire && ! $bloqueDialogue)
                        <p class="conv-autre"><a class="action-secondaire" href="{{ $ecrire }}"><x-public.icone nom="crayon"/>Nouvelle question à cette école</a></p>
                    @elseif ($bloqueDialogue)
                        <p class="indication">L’envoi de nouveaux messages est actuellement suspendu sur votre compte.</p>
                    @endif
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
