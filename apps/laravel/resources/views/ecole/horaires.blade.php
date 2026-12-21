@use('App\Models\PageProposal')
@use('App\Support\AdressesEcole')
<x-mise-en-page :titre="'Horaires · '.$site->displayName()">
    <a href="{{ AdressesEcole::espace($mandat) }}">{{ $mandat->institution->name }}</a>
    <x-contexte :mandat="$mandat" />
    <h2>Horaires enregistrés</h2>
    <p>{{ PageProposal::libelle($site->shifts) }}</p>
    @if ($peutProposer && !$historique->whereIn('status', PageProposal::OUVERTES)->count())
        @if ($apercu)
            <h2>Aperçu pour les familles</h2>
            <p class="dossier">{{ PageProposal::libelle($apercu) }}</p>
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
                <fieldset class="dossier">
                    <legend>Proposer une correction</legend>
                    @foreach (PageProposal::HORAIRES as $cle => $libelle)
                        <label><input type="checkbox" name="horaires[]" value="{{ $cle }}" @checked(in_array($cle, $site->shifts, true))> {{ $libelle }}</label>
                    @endforeach
                    <input type="hidden" name="version" value="{{ $site->page_version }}">
                    <input type="hidden" name="envoi" value="{{ $envoi }}">
                    <button name="geste" value="apercu">Vérifier avant l’envoi</button>
                </fieldset>
            </form>
        @endif
    @endif
    <h2>En cours de vérification et suivi</h2>
    @forelse ($historique as $item)
        <article class="dossier">
            <x-proposition :item="$item"/>
            @if ($peutProposer && in_array($item->status, ['envoyee','precision'], true))
                <form method="POST" action="{{ route('horaires.reagir', [$mandat, $site, $item]) }}">@csrf
                    <input type="hidden" name="revision" value="{{ $item->revision }}">
                    @if ($item->status === 'precision')
                        <label for="message">Précision privée pour NTanova</label>
                        <textarea id="message" name="message" maxlength="500"></textarea>
                        <button name="geste" value="repondre">Répondre</button>
                    @endif
                    @if ($item->author_id === auth()->id())
                        <button name="geste" value="retirer">Retirer ma demande</button>
                    @endif
                </form>
            @endif
        </article>
    @empty
        <p>Aucune demande pour ce site.</p>
    @endforelse
</x-mise-en-page>
