@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Models\ProgramProposal')
@use('App\Support\AdressesEcole')
@use('App\Support\Demandes\Motif')
@use('App\Support\Demandes\SuiviFormation')
@use('App\Support\Enseignement')
@use('App\Actions\Formations\ContenuFormation')
@use('App\Actions\Formations\ElementFormation')
@php
    $etat = $item->status;
    $interne = ! $mandat;
    // Pendant un désaccord, ni l'école ni NTanova ne font avancer la demande.
    $desaccord ??= DesaccordOuvert::sur($site);
    $suivi = SuiviFormation::pour($item, $site, $mandat, auth()->user(), [
        'relecture' => $relecture, 'decision' => $decision, 'publication' => $publication, 'suffixe' => $suffixe ?? '', 'place' => $place ?? null,
        'peutPublierFondateur' => $peutPublierFondateur ?? false, 'sansRepresentation' => $sansRepresentation ?? false, 'ecoleConfirme' => ($ecoleConfirme ?? false) && ! $desaccord, 'desaccord' => $desaccord, 'blocage' => $blocage ?? null,
    ]);
    // Un motif refusé revient dans son champ, et seulement dans celui-là.
    $ecrit = old('demande') === $item->id ? [old('geste') => (string) old('message')] : [];
    $assistee = $suivi->assistee;
    $retrait = in_array($item->operation, ['retirer', 'retirer_groupe'], true);
    // L'école répond d'abord ; ce qu'elle avait demandé se relit dessous.
    $question = $mandat && $item->status === 'precision' ? (string) (collect($item->echanges(true))->where('geste', 'preciser')->last()['texte'] ?? '') : null;
@endphp
<x-ui.demande :demande="$suivi->demande" :question="$question">
    <x-slot:alerte>
        @if ($mandat && $desaccord && DesaccordOuvert::gardePourEcole($item))<p>{{ DesaccordOuvert::POUR_ECOLE }}</p>@endif
        @if ($interne && $etat === 'a_confirmer')
            <p class="indication">L’école peut répondre jusqu’au {{ Enseignement::date($item->confirmation_due_at) }}. Rien ne paraît avant sa réponse.</p>
        @endif
        @if ($suivi->conflit)
            <x-conflit :conflit="$suivi->conflit" :ecole="(bool) $mandat" :assistee="$assistee" :annuler="$suivi->peutAnnuler" :refuser="$suivi->peutRefuser"
                :nouvelle="$mandat && ! $assistee ? app(ElementFormation::class)->reprendre($item, $site, $mandat) : null"/>
        @endif
    </x-slot:alerte>
    <x-slot:suite>
        @if ($item->payload)
            @if (! $suivi->demande->comparaison)
                @include('formations.resume', ['contenu' => ElementFormation::apercu($item), 'afficherMotif' => $interne || $item->parEcole()])
            @elseif (! $suivi->demande->comparaison['dates'])
                <p class="indication">Renseignement du {{ Enseignement::date($item->payload['date']) }}</p>
            @endif
            @if ($assistee && $suivi->ouverte && $item->operation !== 'retirer')
                <p class="indication">Sous la formation, les familles liront : « {{ Enseignement::provenance(ContenuFormation::source($item->evidence['provenance'] ?? null)) }}, le {{ Enseignement::date($item->payload['date']) }} ».</p>
            @endif
        @endif
        @if ($item->follow_up_on)
            <p>À revoir le {{ Enseignement::date($item->follow_up_on) }}</p>
        @endif
        @if ($interne && $relecture && $item->missing)
            <details @if (in_array($etat, ProgramProposal::EN_PREPARATION, true)) open @endif>
                <summary>Demande privée · {{ ProgramProposal::MANQUES[$item->missing] }}</summary>
                <p>{{ $item->evidence['question'] }}</p>
                <p>Origine · {{ ['relecture' => 'Relecture de la fiche', 'ecole' => 'Établissement', 'signalement' => 'Signalement'][$item->evidence['origine']] }}</p>
                @if (isset($item->evidence['contact']))
                    <p>Contact le {{ Enseignement::date($item->evidence['contact']) }} · {{ $item->evidence['canal'] }}</p>
                @endif
                @if (isset($item->evidence['recu']))
                    <p>Réponse du {{ Enseignement::date($item->evidence['recu']) }}</p>
                    <p>{{ $item->evidence['reponse'] }}</p>
                @endif
            </details>
        @endif
        @if ($retire = $item->accordRetire((bool) $mandat))<p><strong>{{ $retire }}</strong></p>@endif
        @foreach ($item->echanges((bool) $mandat) as $echange)
            @continue($question !== null && $loop->last && $echange['geste'] === 'preciser')
            <p><strong>{{ ['preciser' => 'Précision demandée', 'repondre' => 'Réponse', 'refuser' => $assistee ? 'Raison du refus' : 'Motif du refus'][$echange['geste']] }}</strong><br>{{ $echange['texte'] }}</p>
        @endforeach
    </x-slot:suite>
    <x-slot:champs>
        @if ($etat === 'preparee')
            <label>Comment as-tu joint l’établissement ?
                <select name="canal" required>
                    <option value="">Choisir un moyen de contact</option>
                    <option value="appel">Appel</option>
                    <option value="message">Message</option>
                    <option value="rencontre">Rencontre</option>
                </select>
            </label>
            <label>Date du contact<input type="date" name="date" required max="{{ ContenuFormation::jour() }}"></label>
            <x-ui.confirmation name="effectue">J’ai contacté l’établissement.</x-ui.confirmation>
        @elseif ($etat === 'contactee')
            <label>Date de la réponse<input type="date" name="date" required min="{{ $item->evidence['contact'] }}" max="{{ ContenuFormation::jour() }}"></label>
            <label>Réponse reçue, sans coordonnées ni nom de personne<textarea name="reponse" rows="3" maxlength="600" required></textarea></label>
            <x-ui.confirmation name="origine_confirmee">J’ai vérifié que cette réponse vient de l’établissement.</x-ui.confirmation>
        @elseif ($etat === 'precision')
            <x-ui.champ nom="message" :id="'repondre-'.$item->id" libelle="Précision privée pour NTanova" lignes="3" :fautif="false" maxlength="500" required/>
            @if ($mandat)
                <label><input required name="confirmation" type="checkbox" value="1"> Je confirme cette demande au nom de l’établissement.</label>
            @endif
        @elseif ($interne && in_array($etat, ['acceptee', 'confirmee'], true) && ! ($item->parEcole() || $assistee || $retrait))
            <x-avant-correction :site="$site"/>
        @endif
    </x-slot:champs>

    @if ($mandat && $etat === 'a_confirmer')
        <x-reponse-ecole :item="$item" :action="$suivi->action"/>
    @endif
    @foreach (['preciser' => $suivi->peutPreciser, 'refuser' => $suivi->peutRefuser] as $geste => $permis)
        @if ($permis)
            <form method="post" action="{{ $suivi->action }}" autocomplete="off">
                @csrf
                <input type="hidden" name="geste" value="{{ $geste }}">
                <input type="hidden" name="revision" value="{{ $item->revision }}">
                <x-ui.champ nom="message" :id="$geste.'-'.$item->id" :libelle="$geste === 'preciser' ? Motif::QUESTION : Motif::REFUS" lignes="3" :fautif="isset($ecrit[$geste])" :autofocus="isset($ecrit[$geste])" required>{{ $ecrit[$geste] ?? '' }}</x-ui.champ>
                @if ($geste === 'preciser')<x-ui.bouton second>Demander une précision</x-ui.bouton>@else<button type="submit" value="refuser">Refuser</button>@endif
            </form>
        @endif
    @endforeach
    @if ($suivi->peutAnnuler)
        <details>
            <summary>{{ match (true) { ! $mandat => 'Annuler cette démarche', $assistee => 'Retirer mon accord', default => 'Retirer cette demande' } }}</summary>
            <form method="post" action="{{ $suivi->action }}">
                @csrf
                <input type="hidden" name="revision" value="{{ $item->revision }}">
                <button name="geste" value="annuler" class="secondaire">{{ match (true) {
                    $mandat && $assistee => 'Retirer mon accord',
                    (bool) $mandat => 'Confirmer le retrait de ma demande',
                    default => 'Confirmer le retrait de ma proposition',
                } }}</button>
            </form>
        </details>
    @endif
    @if ($etat === 'refusee' || $suivi->conflit)
        <p><a class="lien-compte" href="{{ $mandat ? AdressesEcole::formations($site, $mandat) : ($relecture ? route('admin.formations.site', $site) : $site->adressePublique().'/') }}">Revoir le catalogue de ce site</a></p>
    @endif
    @if (in_array($etat, [...ProgramProposal::A_VERIFIER, 'constatee'], true))
        <p><a class="lien-compte" href="{{ $site->adressePublique() }}/?formation={{ $item->formation->public_code }}">Voir sur la page publique</a></p>
    @endif
</x-ui.demande>
