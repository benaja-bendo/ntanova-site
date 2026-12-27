<x-mise-en-page titre="Représenter une école">
    @if ($site)
        <h2>{{ $site->institution->name }}</h2>
        <p>{{ implode(' · ', array_filter([$site->nomEtVille(), $site->label ? $site->district : null])) }}</p>
        <p><a class="lien-compte" href="{{ route('annuaire') }}">Ce n’est pas votre école ? Cherchez la bonne</a></p>
        @if ($site->private_status !== 'ouvert')
            <x-ui.message>L’espace de cette école est fermé pour le moment : aucune demande ne peut partir. Sa page publique ne change pas. <a href="{{ route('aide.index') }}">Demander de l’aide</a></x-ui.message>
        @else
            <p>Une demande ne donne aucun accès. NTanova vérifie chacune auprès de l’école, même quand plusieurs personnes en font une.</p>
            <form class="dossier" method="post" action="{{ route('representation.envoyer') }}">
                @csrf
                @if ($declaration)
                    <input type="hidden" name="signalement" value="{{ $declaration->id }}">
                @else
                    <input type="hidden" name="numero" value="{{ $site->public_number }}">
                @endif
                <label for="role">Quelle fonction exercez-vous sur ce site ?</label>
                <select id="role" name="role">
                    <option value="gestionnaire_de_page">Je tiens la page de l’école</option>
                    <option value="directeur" @selected(old('role')==='directeur')>Je dirige ce site</option>
                </select>
                <p>La gestion de page permet de proposer des corrections. Elle ne donne aucun pouvoir sur l’équipe.</p>
                <label for="message">Précisez votre fonction et la démarche de l’école</label>
                <p class="indication">N’ajoutez ni pièce d’identité, ni dossier d’élève. NTanova vérifiera votre fonction directement auprès de l’école.</p>
                <textarea name="message" minlength="8" maxlength="500" required id="message">{{ old('formulaire') ? '' : old('message') }}</textarea>
                <button>Demander la vérification</button>
            </form>
        @endif
    @else
        <p>Sur la <a href="{{ route('annuaire') }}">page de votre école</a>, choisissez « Je représente cette école ».</p>
        <p>École absente ? <a href="{{ route('signalements.index') }}">Déclarez-la</a> puis suivez votre signalement. Dès que NTanova identifie le site, vous pourrez demander sa gestion.</p>
    @endif
    <h2>Mes demandes</h2>
    @forelse ($demandes as $item)
        <article class="dossier">
            <x-representation :item="$item"/>
            <x-etapes-representation :item="$item"/>
            @if (in_array($item->status,$item::OUVERTES,true))
                @php($ici = old('formulaire') === $item->id)
                <form method="post" action="{{ route('representation.reagir',$item) }}" @if ($ici) id="saisie" data-non-envoye @endif>
                    @csrf
                    <input type="hidden" name="formulaire" value="{{ $item->id }}">
                    <input type="hidden" name="revision" value="{{ $item->revision }}">
                    @if ($item->status === 'precision')
                        <x-ui.champ nom="message" :id="'precision-'.$item->id" libelle="Votre réponse" :lignes="3" maxlength="500" :fautif="$ici">{{ $ici ? old('message') : '' }}</x-ui.champ>
                        <button name="geste" value="repondre">Répondre</button>
                    @endif
                    <button name="geste" value="retirer">Retirer ma demande</button>
                </form>
            @endif
        </article>
    @empty
        <x-ui.vide>Aucune demande pour le moment.</x-ui.vide>
    @endforelse
    {{ $demandes->links() }}
    @if (config('espaces.simulation'))
        <p><a class="lien-compte" href="{{ route('simulation.courrier') }}">Lire les courriels de démonstration</a></p>
    @endif
</x-mise-en-page>
