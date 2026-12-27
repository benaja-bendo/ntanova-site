@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Actions\Pages\RetourEnLigne')
@use('App\Actions\Rubriques\MasquerPhoto')
@use('App\Models\CampusSectionProposal')
@use('App\Support\AdressesEcole')
@use('App\Support\Demandes\Motif')
@use('App\Support\Demandes\SuiviRubrique')
@use('App\Support\Enseignement')
@php
    $acteur = auth()->user();
    $depuisFile = (bool) ($depuisFile ?? false);
    // Pendant un désaccord, ni l'école ni NTanova ne font avancer la demande.
    $desaccord ??= DesaccordOuvert::sur($site);
    $suivi = SuiviRubrique::pour($item, $site, $mandat, $acteur, [
        'relecture' => $relecture, 'decision' => $decision, 'publication' => $publication, 'depuisFile' => $depuisFile, 'suffixe' => $suffixe ?? '', 'place' => $place ?? null,
        'peutPublierFondateur' => $peutPublierFondateur ?? false, 'sansRepresentation' => $sansRepresentation ?? false, 'ecoleConfirme' => ($ecoleConfirme ?? false) && ! $desaccord, 'desaccord' => $desaccord, 'blocage' => $blocage ?? null, 'aReprendre' => $aReprendre ?? false, 'entier' => $entier ?? false,
    ] + (isset($aUnCompte) ? ['aUnCompte' => $aUnCompte] : []));
    $photo = $suivi->photo;
    // Une réponse refusée revient dans son champ, et seulement dans celui-là.
    $ecrit = old('demande') === $item->id ? [old('geste', 'publier') => (string) old('message', old('motif'))] : [];
    // L'école répond d'abord ; ce qu'elle avait demandé se relit dessous.
    $question = $mandat && $item->status === 'precision' ? (string) (collect($item->echanges(true))->where('geste', 'preciser')->last()['texte'] ?? '') : null;
@endphp
<x-ui.demande :demande="$suivi->demande" :rouge="$rouge ?? true" :question="$question">
    <x-slot:alerte>
        @if ($mandat && $desaccord && DesaccordOuvert::gardePourEcole($item))<p>{{ DesaccordOuvert::POUR_ECOLE }}</p>@endif
        @if (! $mandat && $depuisFile && array_key_exists($item->section, CampusSectionProposal::RUBRIQUES))
            <p><a class="lien-compte" href="{{ route('admin.rubriques.site', [$site, $item->section]) }}">Voir la rubrique</a></p>
        @endif
        @if (! $mandat && $suivi->assistee && $item->status === 'a_confirmer')
            <p class="indication">L’école peut répondre jusqu’au {{ Enseignement::date($item->confirmation_due_at) }}. Rien ne paraît avant sa réponse.</p>
        @endif
        @if ($suivi->conflit)
            <x-conflit :conflit="$suivi->conflit" :ecole="(bool) $mandat" :assistee="$suivi->assistee" :annuler="$suivi->peutAnnuler && ! $mandat" :refuser="$suivi->peutRefuser"
                :nouvelle="$mandat && ! $suivi->assistee && array_key_exists($item->section, CampusSectionProposal::RUBRIQUES) ? AdressesEcole::rubrique($site, $item->section, $mandat).'#formulaire-rubrique' : null"/>
        @endif
        @if ($item->urgent && filled($item->urgent_reason))
            <p><strong>Motif d’urgence :</strong> {{ $item->urgent_reason }}</p>
        @endif
        @if ($suivi->ouverte)<x-photo-retiree :item="$item" :site="$site" :ecole="(bool) $mandat"/><x-mot-retire :item="$item" :site="$site" :ecole="(bool) $mandat"/>@endif
    </x-slot:alerte>
    <x-slot:suite>
        @if ($suivi->ouverte && ($photo['kind'] ?? null) === 'cover')
            <div id="cadrage-{{ $item->id }}" class="apercu-cadrage">
                @foreach (['ordinateur' => 'Sur la page, à l’ordinateur', 'telephone' => 'Sur la page, au téléphone'] as $ecran => $libelle)
                    <figure class="cadrage-{{ $ecran }}">
                        <div><img src="{{ AdressesEcole::rubriqueApercu($site, $item, $mandat) }}" alt="" width="{{ $photo['width'] }}" height="{{ $photo['height'] }}"></div>
                        <figcaption class="indication">{{ $libelle }}</figcaption>
                    </figure>
                @endforeach
            </div>
        @endif
        @if (! $mandat && $suivi->ouverte && $photo && MasquerPhoto::permis($acteur, $item))
            <x-masques :item="$item" :site="$site" :depuis-file="$depuisFile" :suffixe="$suffixe ?? ''"/>
        @endif
        @if (! $mandat && $suivi->ouverte)<x-alerte-enseigne :item="$item"/>@endif
        @if ($retire = $item->accordRetire((bool) $mandat))<p><strong>{{ $retire }}</strong></p>@endif
        @foreach ($item->echanges((bool) $mandat) as $echange)
            @continue($question !== null && $loop->last && $echange['geste'] === 'preciser')
            <p><strong>{{ ['preciser' => 'Précision demandée', 'repondre' => 'Réponse', 'refuser' => $suivi->assistee ? 'Raison du refus' : 'Motif du refus'][$echange['geste']] ?? 'Échange' }}</strong><br>{{ $echange['texte'] }}</p>
        @endforeach
    </x-slot:suite>
    <x-slot:champs>
        @if ($item->status === 'precision')
            @if ($mandat)
                <x-ui.champ nom="message" :id="'repondre-'.$item->id" libelle="Réponse à NTanova" lignes="3" :fautif="isset($ecrit['repondre'])" required maxlength="500">{{ $ecrit['repondre'] ?? '' }}</x-ui.champ>
                <x-ui.confirmation name="confirmation">Je confirme cette demande au nom de l’établissement.</x-ui.confirmation>
            @else
                <x-ui.champ nom="message" :id="'repondre-'.$item->id" libelle="Réponse" :value="$ecrit['repondre'] ?? ''" :fautif="isset($ecrit['repondre'])" required maxlength="500"/>
            @endif
        @elseif ($suivi->aPublier && $photo)
            <x-ui.confirmation name="confirmer">J’ai regardé la photo : aucun enfant ni personne reconnaissable, aucun numéro privé lisible.</x-ui.confirmation>
        @elseif ($suivi->aPublier)
            <label>{{ $suivi->retrait ? 'Pourquoi le retirer' : 'Pourquoi publier cette correction' }} (gardé en privé) <input type="text" name="motif" value="{{ $ecrit['publier'] ?? '' }}" required minlength="3" maxlength="500"></label>
            <x-ui.confirmation name="confirmer">Je confirme : {{ $suivi->retrait ? 'cela disparaît de la page publique.' : 'cette correction part sur la page publique.' }}</x-ui.confirmation>
        @endif
        @if (! $mandat && ($suivi->aPublier || in_array($item->status, ['acceptee', 'confirmee'], true)) && ! ($suivi->retrait || $item->parEcole() || $suivi->assistee || $suivi->visiteSeule))
            <x-avant-correction :site="$site"/>
        @endif
    </x-slot:champs>

    @if ($mandat && $item->status === 'a_confirmer')
        <x-reponse-ecole :item="$item" :action="$suivi->action" :autorise="$suivi->peutRepondre"/>
    @endif
    @if ($suivi->aTransmettre && ! $suivi->conflit && ! $suivi->demande->principal)
        <p>Cette école a maintenant un compte : c’est elle qui confirme.</p>
    @endif
    @if ($suivi->peutPreciser)
        <form method="post" action="{{ $suivi->action }}">
            @csrf
            @if ($depuisFile)<input type="hidden" name="retour" value="index">@endif
            <input type="hidden" name="geste" value="preciser">
            <input type="hidden" name="revision" value="{{ $item->revision }}">
            <x-ui.champ nom="message" :id="'preciser-'.$item->id" libelle="{{ Motif::QUESTION }}" lignes="3" :fautif="isset($ecrit['preciser'])" :autofocus="isset($ecrit['preciser'])" required>{{ $ecrit['preciser'] ?? '' }}</x-ui.champ>
            <x-ui.bouton second>Demander une précision</x-ui.bouton>
        </form>
    @endif
    @if ($suivi->peutRefuser)
        <form method="post" action="{{ $suivi->action }}">
            @csrf
            @if ($depuisFile)<input type="hidden" name="retour" value="index">@endif
            <input type="hidden" name="geste" value="refuser">
            <input type="hidden" name="revision" value="{{ $item->revision }}">
            <x-ui.champ nom="message" :id="'refuser-'.$item->id" libelle="{{ Motif::REFUS }}" lignes="3" :fautif="isset($ecrit['refuser'])" :autofocus="isset($ecrit['refuser'])" required>{{ $ecrit['refuser'] ?? '' }}</x-ui.champ>
            @if ($suivi->revient)<p class="indication">Si tu refuses, {{ $suivi->revient.RetourEnLigne::PHRASE }}, tout de suite.</p>@endif
            <button type="submit" value="refuser">Refuser</button>
        </form>
    @endif
    @if ($suivi->peutAnnuler)
        <form method="post" action="{{ $suivi->action }}">
            @csrf
            @if (! $mandat && $depuisFile)<input type="hidden" name="retour" value="index">@endif
            <input type="hidden" name="geste" value="annuler">
            <input type="hidden" name="revision" value="{{ $item->revision }}">
            @if ($suivi->revient)<p class="indication">{{ $mandat ? 'Si vous retirez cette demande' : 'Si tu annules' }}, {{ $suivi->revient.RetourEnLigne::PHRASE }}, tout de suite.</p>@endif
            {{-- Annuler sa propre demande n'est pas une alerte : le rouge reste à ce qui attend. --}}
            <button type="submit" @if ($mandat) value="retirer" @else class="secondaire" @endif>{{ match (true) { ! $mandat => 'Annuler', $suivi->assistee => 'Retirer mon accord', default => 'Retirer cette demande' } }}</button>
        </form>
    @endif
</x-ui.demande>
