@use('App\Models\CampusPublicationProposal')
@use('App\Models\ProgramProposal')
@use('App\Support\AdressesEcole')
@use('App\Support\Enseignement')
@use('App\Actions\Formations\ContenuFormation')
@use('App\Actions\Formations\ComparerFormation')
@use('App\Actions\Formations\ElementFormation')
@php
    $acteur = auth()->user();
    $etat = $item->status;
    $interne = !$mandat;
    $auteur = $item->author_id === $acteur->id;
    $assistee = $item->assistee();
    $propose = ($mandat && $item->membership_id) || ($interne && $auteur && !$item->membership_id);
    $autre = !$item->participe($acteur);
    $ouverte = in_array($etat,[...ProgramProposal::EN_PREPARATION,...ProgramProposal::EN_COURS],true);
    $conflit = $ouverte ? app(ElementFormation::class)->conflit($item) : null;
    $comparaison = app(ComparerFormation::class)->handle($item, $site);
    // Préparée avant que l'école ait son compte : elle part chez elle au lieu d'être relue ici.
    $aTransmettre = $interne && !$assistee && !$item->membership_id && ($ecoleConfirme ?? false) && in_array($etat,ProgramProposal::EN_COURS,true);
    // Le message de conflit et les boutons lisent les mêmes droits : l'un n'annonce jamais un geste absent de l'autre.
    $peutAnnuler = $ouverte && ($interne && $assistee ? $relecture && ($auteur || $decision) : $propose && !$autre);
    $peutPreciser = $interne && $autre && $relecture && !$assistee && !$aTransmettre && in_array($etat,['envoyee','acceptee'],true);
    $peutRefuser = $interne && $autre && $relecture && $decision && !$assistee && ($etat === 'envoyee' || ($conflit && in_array($etat,ProgramProposal::EN_COURS,true)));
    $action = AdressesEcole::formationsAgir($site, $item, $mandat);
@endphp
<article class="dossier" id="demande-{{ $item->id }}">
    <h3 class="mt-0">{{ $mandat && $assistee ? 'Proposé par NTanova : '.Str::lcfirst(ElementFormation::intitule($item)) : ElementFormation::intitule($item) }}</h3>
    @if ($interne)
        <p><strong>{{ $site->institution->name }}</strong><br>@include('formations.lieu')</p>
    @endif
    <p><span class="pastille-etat {{ $item->pastille() }}">{{ $mandat && $etat === 'envoyee' ? 'En cours de vérification' : $item->etat((bool) $mandat) }}</span></p>
    @if ($conflit)
        <x-conflit :conflit="$conflit" :ecole="(bool) $mandat" :assistee="$assistee" :annuler="$peutAnnuler" :refuser="$peutRefuser" :preciser="$peutPreciser"
            :nouvelle="$mandat && !$assistee ? app(ElementFormation::class)->reprendre($item, $site, $mandat) : null"/>
    @endif
    @if ($item->payload)
        @if ($comparaison)
            <p><strong>{{ $item->formation->title }}</strong></p>
            @if ($ouverte)
                <x-comparaison :comparaison="$comparaison"/>
            @else
                <details>
                    <summary>Lire cette demande en entier</summary>
                    <x-comparaison :comparaison="$comparaison"/>
                </details>
            @endif
            @if (!$comparaison['dates'])
                <p class="indication">Renseignement du {{ Enseignement::date($item->payload['date']) }}</p>
            @endif
        @else
            @include('formations.resume',['contenu'=>ElementFormation::apercu($item),'afficherMotif'=>$interne || $item->parEcole()])
        @endif
        <p class="indication">{{ match (true) {
            $item->parEcole() => 'Proposée par l’établissement',
            $item->founder_exception => 'Publiée par NTanova',
            $assistee => 'Préparée par NTanova le '.Enseignement::date($item->proposed_at).'.',
            default => 'Préparée avec NTanova',
        } }}</p>
        @if ($assistee && $ouverte && $item->operation !== 'retirer')
            <p class="indication">Sous la formation, les familles liront : « {{ Enseignement::provenance(ContenuFormation::source($item->evidence['provenance'] ?? null)) }}, le {{ Enseignement::date($item->payload['date']) }} ».</p>
        @endif
        @if ($interne && $etat === 'a_confirmer')
            <p>L’école peut répondre jusqu’au {{ Enseignement::date($item->confirmation_due_at) }}. Rien ne paraît avant sa réponse.</p>
        @endif
        @if ($interne && $relecture && isset($item->evidence['provenance']))
            <p>Source : {{ CampusPublicationProposal::ORIGINES[$item->evidence['provenance']['source_origin']] }}, le {{ Enseignement::date($item->evidence['provenance']['source_date']) }} · {{ $item->evidence['provenance']['source_reference'] }}</p>
        @endif
    @elseif ($item->formation)
        <p><strong>{{ $item->formation->title }}</strong></p>
    @endif
    @if ($item->follow_up_on)
        <p>À revoir le {{ Enseignement::date($item->follow_up_on) }}</p>
    @endif
    @if ($interne && $relecture && $item->missing)
        <details @if (in_array($etat,ProgramProposal::EN_PREPARATION,true)) open @endif>
            <summary>Demande privée · {{ ProgramProposal::MANQUES[$item->missing] }}</summary>
            <p>{{ $item->evidence['question'] }}</p>
            <p>Origine · {{ ['relecture'=>'Relecture de la fiche','ecole'=>'Établissement','signalement'=>'Signalement'][$item->evidence['origine']] }}</p>
            @if (isset($item->evidence['contact']))
                <p>Contact le {{ Enseignement::date($item->evidence['contact']) }} · {{ $item->evidence['canal'] }}</p>
            @endif
            @if (isset($item->evidence['recu']))
                <p>Réponse du {{ Enseignement::date($item->evidence['recu']) }}</p>
                <p>{{ $item->evidence['reponse'] }}</p>
            @endif
        </details>
    @endif
    @if ($propose && $interne && !$conflit)
        @if (in_array($etat,['preparee','contactee'],true))
            <form method="post" action="{{ $action }}" autocomplete="off">
                @csrf
                <input type="hidden" name="revision" value="{{ $item->revision }}">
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
                    <label><input type="checkbox" name="effectue" value="1" required> J’ai contacté l’établissement.</label>
                    <button name="geste" value="contacter">Enregistrer le contact effectué</button>
                @else
                    <label>Date de la réponse<input type="date" name="date" required min="{{ $item->evidence['contact'] }}" max="{{ ContenuFormation::jour() }}"></label>
                    <label>Réponse reçue, sans coordonnées ni nom de personne<textarea name="reponse" rows="3" maxlength="600" required></textarea></label>
                    <label><input type="checkbox" name="origine_confirmee" value="1" required> J’ai vérifié que cette réponse vient de l’établissement.</label>
                    <button name="geste" value="recueillir">Consigner la réponse</button>
                @endif
            </form>
        @elseif ($etat === 'recue')
            <p><a href="{{ route('admin.formations.completer',[$site,$item]) }}">Préparer la modification avec cette réponse</a></p>
        @endif
    @endif
    @foreach ($item->echanges((bool) $mandat) as $echange)
        <p><strong>{{ ['preciser'=>'Précision demandée','repondre'=>'Réponse','refuser'=>$assistee ? 'Raison du refus' : 'Motif du refus'][$echange['geste']] }}</strong><br>{{ $echange['texte'] }}</p>
    @endforeach
    @if ($mandat && $etat === 'a_confirmer')
        <x-reponse-ecole :item="$item" :action="$action" :conflit="$conflit"/>
    @endif
    @if ($aTransmettre && !$conflit)
        <p>Cette école a maintenant un compte : c’est elle qui confirme.</p>
        @if ($relecture && ($auteur || $decision))
            <form method="post" action="{{ $action }}">
                @csrf
                <input type="hidden" name="revision" value="{{ $item->revision }}">
                <button name="geste" value="transmettre">Envoyer à l’école</button>
            </form>
        @endif
    @endif
    @if ($propose && $etat === 'precision' && !$conflit)
        <form method="post" action="{{ $action }}" autocomplete="off">
            @csrf
            <input type="hidden" name="revision" value="{{ $item->revision }}">
            <label>Précision privée pour NTanova<textarea name="message" rows="3" maxlength="500" required></textarea></label>
            @if ($mandat)
                <label><input required name="confirmation" type="checkbox" value="1"> Je confirme cette demande au nom de l’établissement.</label>
            @endif
            <button name="geste" value="repondre">Répondre et confirmer</button>
        </form>
    @endif
    @if ($peutPreciser || $peutRefuser)
        <form method="post" action="{{ $action }}" autocomplete="off">
            @csrf
            <input type="hidden" name="revision" value="{{ $item->revision }}">
            <label>{{ $peutPreciser ? 'Question ou motif' : 'Motif' }} à transmettre<textarea name="message" rows="2" maxlength="500"></textarea></label>
            @if ($peutPreciser)
                <button name="geste" value="preciser" class="secondaire">Demander une précision</button>
            @endif
            @if ($peutRefuser)
                <button name="geste" value="refuser">Refuser avec ce motif</button>
            @endif
            @if ($decision && $etat === 'envoyee' && !$conflit && !$aTransmettre)
                <button name="geste" value="approuver">Accepter la proposition</button>
            @endif
        </form>
    @endif
    @if ($interne && $publication && $item->publiablePar($acteur) && in_array($etat,['acceptee','confirmee'],true) && !$conflit && !$aTransmettre)
        <form method="post" action="{{ route('admin.formations.publier',[$site,$item]) }}" id="publier-{{ $item->id }}">
            @csrf
            <p><strong>{{ $etat === 'confirmee' ? 'Confirmé par l’école' : 'Accepté' }}, pas encore en ligne.</strong></p>
            <input type="hidden" name="revision" value="{{ $item->revision }}">
            @unless ($item->parEcole() || $assistee || in_array($item->operation, ['retirer', 'retirer_groupe'], true))<x-avant-correction :site="$site"/>@endunless
            <button>Publier sur la page publique</button>
        </form>
    @endif
    @if ($peutAnnuler)
        <details>
            <summary>{{ $mandat && $assistee ? 'Retirer mon accord' : 'Annuler cette démarche' }}</summary>
            <form method="post" action="{{ $action }}">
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
    @if ($etat === 'refusee' || $conflit)
        <p><a href="{{ $mandat ? AdressesEcole::formations($site, $mandat) : ($relecture ? route('admin.formations.site',$site) : $site->adressePublique().'/') }}">Revoir le catalogue de ce site</a></p>
    @endif
    @if (in_array($etat,[...ProgramProposal::A_VERIFIER,'constatee'],true))
        <p><a href="{{ $site->adressePublique() }}/?formation={{ $item->formation->public_code }}">Voir sur la page publique</a></p>
    @endif
</article>
