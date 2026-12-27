@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Models\PageProposal')
@use('App\Support\AdressesEcole')
@php($desaccord = DesaccordOuvert::sur($site))
<x-mise-en-page :mandat="$mandat" :titre="'Horaires · '.$site->displayName()" :retour="['adresse' => AdressesEcole::espace($mandat), 'libelle' => 'Mon espace école']">
    <x-contexte :mandat="$mandat" :site="$site"/>
    @unless ($apercu && $peutEnvoyer)
        <h2>{{ $site->publication === \App\Enums\Publication::Publiee ? 'Aujourd’hui sur la page' : 'Aujourd’hui dans le brouillon' }}</h2>
        <p>{{ PageProposal::libelle($site->shifts) }}</p>
    @endunless
    @if ($peutEnvoyer)
        <x-avant-envoi :desaccord="$desaccord"/>
        @if ($apercu)
            <h2>Relisez, puis envoyez</h2>
            <p class="prix-dit">{{ PageProposal::phrase($apercu) }}</p>
            @if (PageProposal::demiJournees($apercu))
                <p>« Toute la journée » comprend déjà le matin et l’après-midi. Si aucun cours ne se limite à une demi-journée, touchez « Modifier » et gardez « Toute la journée ».</p>
            @endif
            <div class="dossier"><x-comparaison :comparaison="$comparaison" :niveau="3"/></div>
            <p>L’équipe NTanova vérifiera cette demande avant publication.</p>
            <form method="POST" action="{{ route('horaires.fiche', [$mandat, $site]) }}">@csrf
                @foreach ($apercu as $valeur)<input type="hidden" name="horaires[]" value="{{ $valeur }}">@endforeach
                <input type="hidden" name="version" value="{{ $site->page_version }}">
                <input type="hidden" name="envoi" value="{{ $envoi }}">
                <button name="geste" value="envoyer">Envoyer à NTanova</button>
                <a href="{{ route('horaires.fiche', [$mandat, $site]) }}">Modifier</a>
            </form>
        @else
            <form method="POST" action="{{ route('horaires.fiche', [$mandat, $site]) }}">@csrf
                <fieldset class="jours">
                    <legend>À quels moments avez-vous cours ?</legend>
                    @foreach (PageProposal::HORAIRES as $cle => $libelle)
                        <label><input type="checkbox" name="horaires[]" value="{{ $cle }}" @checked(in_array($cle, (array) old('horaires', $site->shifts), true))> {{ $libelle }}</label>
                    @endforeach
                </fieldset>
                <x-erreur champ="horaires" viser/>
                <p class="indication">Touchez tous les moments qui conviennent. Les jours et les heures exactes se donnent pour chaque groupe, dans « Formations ».</p>
                <input type="hidden" name="version" value="{{ $site->page_version }}">
                <input type="hidden" name="envoi" value="{{ $envoi }}">
                <button name="geste" value="apercu" data-patience="Un instant…">Voir le résumé</button>
            </form>
        @endif
    @elseif ($peutProposer)
        <p class="indication">{{ $enCours->author_id === auth()->id()
            ? 'Vos nouveaux horaires attendent. Pour en envoyer d’autres, retirez d’abord la demande ci-dessous.'
            : 'Une autre personne de votre équipe a envoyé cette demande. Elle peut la retirer ; sinon, attendez la réponse de NTanova.' }}</p>
    @endif
    <h2>Vos demandes</h2>
    @forelse ($historique as $item)
        <article class="dossier" id="demande-{{ $item->id }}">
            @php($conflit = $item->is($enCours) && $peutEnvoyer)
            @php($aRepondre = $peutProposer && $item->is($enCours) && $item->status === 'precision' && ! $conflit)
            {{-- La réponse d'abord, le rappel de la demande dessous. --}}
            @if ($aRepondre)
                <p class="geste-motif question-ntanova"><strong>Précision demandée</strong><br>{{ collect($item->dialogue)->where('geste', 'preciser')->last()['texte'] ?? '' }}</p>
            @else
                <x-proposition :item="$item" :site="$site" :desaccord="$desaccord" ecole/>
            @endif
            @if ($aRepondre || ($peutProposer && $item->is($enCours) && $item->author_id === auth()->id()))
                <form method="POST" action="{{ route('horaires.reagir', [$mandat, $site, $item]) }}">@csrf
                    <input type="hidden" name="revision" value="{{ $item->revision }}">
                    @if ($aRepondre)
                        <label for="message">Précision privée pour NTanova</label>
                        <textarea id="message" name="message" maxlength="500"></textarea>
                        <button name="geste" value="repondre">Répondre</button>
                    @endif
                    @if ($item->author_id === auth()->id())
                        <button name="geste" value="retirer">Retirer cette demande</button>
                    @endif
                </form>
            @endif
            @if ($aRepondre)<x-proposition :item="$item" :site="$site" :desaccord="$desaccord" ecole/>@endif
        </article>
    @empty
        <x-ui.vide>Aucune demande pour ce site.</x-ui.vide>
    @endforelse
</x-mise-en-page>
