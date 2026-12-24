<x-mise-en-page :mandat="$mandat" titre="Accès aux archives">
    <x-contexte :mandat="$mandat"/>
    <x-essai-scolaire/>
    <h2>{{ $site->displayName() }}</h2>
    <p>Choisissez un document validé pour une inscription terminée. Chaque décision porte sur une seule personne et indique le premier jour sans accès.</p>
    <h2>Corrections demandées</h2>
    @forelse ($corrections as $demande)
        <article class="dossier">
            <h3>{{ $demande->autorisation->document->title }}</h3>
            <p>{{ $demande->autorisation->inscription->dossier->reference }} · réf. {{ substr($demande->id,-8) }}</p>
            <p>{{ $demande->reason }}</p>
            <form method="post" action="{{ route('archives.repondre',[$mandat,$site,$demande]) }}">
                @csrf
                <label>Réponse
                    <select name="decision" required>
                        <option value="">Choisir</option>
                        <option value="contact">Demander un échange avec le secrétariat</option>
                        <option value="maintenu">Maintenir le document</option>
                        @if ($demande->possibilites->isNotEmpty())
                            <option value="remplace">Remplacer le document et retirer l’ancien accès</option>
                        @endif
                    </select>
                </label>
                @if ($demande->possibilites->isNotEmpty())
                    <label>En cas de remplacement, nouvelle autorisation
                        <select name="autorisation">
                            <option value="">Aucun remplacement</option>
                            @foreach ($demande->possibilites as $nouveau)
                                <option value="{{ $nouveau->id }}">{{ $nouveau->document->title }} · réf. {{ substr($nouveau->document->id,-8) }}</option>
                            @endforeach
                        </select>
                    </label>
                @else
                    <p>Pour remplacer le document, faites valider puis autorisez la nouvelle version pour cette inscription.</p>
                @endif
                <x-ui.confirmation name="confirmation" value="on">J’ai examiné la demande et vérifié la réponse.</x-ui.confirmation>
                <button>Répondre à la demande</button>
            </form>
        </article>
    @empty
        <x-ui.vide>Aucune demande en attente.</x-ui.vide>
    @endforelse
    {{ $corrections->links() }}
    <h2>Inscriptions terminées</h2>
    @forelse ($anciens as $lien)
        <article class="dossier">
            <h3>{{ $lien->inscription->dossier->alias }}</h3>
            <p>{{ $lien->inscription->dossier->reference }} · {{ $lien->school_year }} · {{ $lien->user->email }}</p>
            @forelse ($lien->inscription->documents as $document)
                <details>
                    <summary>{{ $document->title }} · réf. {{ substr($document->id,-8) }}</summary>
                    @if ($acces=$autorisations->get($document->id))
                        <p>Accès jusqu’au {{ $acces->expires_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }} à minuit.</p>
                        <form method="post" action="{{ route('archives.retirer',[$mandat,$site,$acces]) }}">
                            @csrf
                            <x-ui.confirmation name="confirmation" value="on">Je retire cet accès uniquement.</x-ui.confirmation>
                            <button class="secondaire">Retirer l’accès à cette archive</button>
                        </form>
                    @else
                        <form method="post" action="{{ route('archives.accorder',[$mandat,$site,$lien,$document]) }}">
                            @csrf
                            <label>Premier jour sans accès <input type="date" name="fin" required></label>
                            <x-ui.confirmation name="confirmation" value="on">J’ai vérifié le destinataire, le document et l’échéance.</x-ui.confirmation>
                            <button>Autoriser ce document</button>
                        </form>
                    @endif
                </details>
            @empty
                <x-ui.vide>Aucun document validé.</x-ui.vide>
            @endforelse
        </article>
    @empty
        <x-ui.vide>Aucune inscription terminée avec un lien étudiant vérifié.</x-ui.vide>
    @endforelse
    {{ $anciens->links() }}
</x-mise-en-page>
