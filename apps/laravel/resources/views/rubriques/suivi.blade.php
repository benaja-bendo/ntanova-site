@use('App\Actions\Pages\PublierBrouillon')
@use('App\Actions\Rubriques\ComparerRubrique')
@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Actions\Rubriques\ElementRubrique')
@use('App\Actions\Rubriques\MasquerPhoto')
@use('App\Actions\Rubriques\ProposerRubrique')
@use('App\Enums\Publication')
@use('App\Models\CampusSectionProposal')
@use('App\Support\AdressesEcole')
@use('App\Support\Enseignement')
@php
    $acteur = auth()->user();
    $action = AdressesEcole::rubriqueAgir($site, $item, $mandat);
    $participe = $item->participe($acteur);
    $auteur = $item->author_id === $acteur->id;
    $assistee = $item->assistee();
    $depuisFile = (bool) ($depuisFile ?? false);
    $ouverte = in_array($item->status, CampusSectionProposal::EN_COURS, true);
    $cible = app(ElementRubrique::class)->cible($item);
    $comparaison = app(ComparerRubrique::class)->handle($item, $site, $mandat);
    $conflit = $ouverte ? app(ElementRubrique::class)->conflit($item, $site) : null;
    // Préparée avant que l'école ait son compte : elle part chez elle au lieu d'être relue ici.
    $aTransmettre = ! $mandat && ! $assistee && ! $item->membership_id && ! $item->urgent && $ouverte && ($ecoleConfirme ?? false);
    // Le message de conflit et les boutons lisent les mêmes droits : l'un n'annonce jamais un geste absent de l'autre.
    $peutPreciser = ! $mandat && $relecture && ! $participe && ! $assistee && ! $aTransmettre && in_array($item->status, ['envoyee', 'acceptee'], true);
    $peutAnnuler = ! $mandat && $relecture && $ouverte && ($assistee ? $auteur || $decision : ! $item->membership_id && $auteur);
    // Une réponse refusée revient dans son champ, et seulement dans celui-là.
    $ecrit = old('demande') === $item->id ? [old('geste', 'publier') => old('message', old('motif'))] : [];
    $peutRefuser = ! $mandat && $decision && ! $participe && ! $assistee && ($item->status === 'envoyee' || $conflit);
    $retrait = $item->operation === 'retirer';
    $photoProposee = $item->section === 'photos' && ! $retrait ? $item->payload['apres'] : null;
    $deNtanova = ! $mandat && ! $item->membership_id && ! $conflit && in_array($item->section, PublierBrouillon::RUBRIQUES_ADMISSIBLES, true);
    // Sans compte d'école, personne d'autre ne relira : son auteur la publie.
    $aPublier = $deNtanova && ($peutPublierFondateur ?? false) && ($sansRepresentation ?? false) && $item->author_id === $acteur->id
        && $item->status === 'envoyee' && $site->publication === Publication::Publiee;
    // Commun à plusieurs sites : la direction de l'établissement répond, pas celle d'un seul site.
    $peutRepondre = ! $mandat || ! app(ElementRubrique::class)->estCommun($item) || app(ProposerRubrique::class)->peutCommun($acteur, $site, $mandat);
    $avecLaPage = $deNtanova && ! $retrait && in_array($item->status, ['envoyee', 'acceptee'], true) && $site->publication === Publication::Brouillon;
    $etat = match (true) {
        $aPublier => $retrait ? 'Retrait à confirmer' : 'À publier',
        $avecLaPage => 'Paraîtra avec la page',
        default => $item->etat((bool) $mandat),
    };
@endphp
<article class="dossier" id="demande-{{ $item->id }}">
    @if (! $mandat && $depuisFile)
        <p class="indication mt-0">
            <strong>{{ $site->institution->name }}</strong>
            @if ($site->label) · {{ $site->label }}@endif
            @if ($site->public_number) · nº {{ $site->public_number }}@endif
            @if (array_key_exists($item->section, CampusSectionProposal::RUBRIQUES))
                · <a href="{{ route('admin.rubriques.site', [$site, $item->section]) }}">Voir la rubrique</a>
            @endif
        </p>
    @endif
    <p>
        @if ($item->urgent)<span class="pastille-etat pastille-urgent">Prioritaire · Retrait urgent</span>@endif
        <strong>{{ CampusSectionProposal::TOUTES_RUBRIQUES[$item->section] ?? $item->section }}</strong>
        @if ($ouverte)
            @if ($cible) · {{ $cible }}@endif
        @else
            · {{ ContenuRubrique::detail($item) }}
        @endif
        · <span class="pastille-etat {{ $item->pastille() }}">{{ $etat }}</span>
    </p>
    @if ($assistee)
        <p class="indication">Préparée par NTanova le {{ Enseignement::date($item->created_at) }}.@if (! $mandat && $item->status === 'a_confirmer') L’école peut répondre jusqu’au {{ Enseignement::date($item->confirmation_due_at) }}. Rien ne paraît avant sa réponse.@endif</p>
    @endif
    @if ($conflit)
        <x-conflit :conflit="$conflit" :ecole="(bool) $mandat" :assistee="$assistee" :annuler="$peutAnnuler" :refuser="$peutRefuser" :preciser="$peutPreciser"
            :nouvelle="$mandat && ! $assistee && array_key_exists($item->section, CampusSectionProposal::RUBRIQUES) ? AdressesEcole::rubrique($site, $item->section, $mandat).'#formulaire-rubrique' : null"/>
    @endif
    @if ($item->urgent && filled($item->urgent_reason))
        <p><strong>Motif d’urgence :</strong> {{ $item->urgent_reason }}</p>
    @endif
    @if ($ouverte)
        <x-comparaison :comparaison="$comparaison"/>
    @else
        <details>
            <summary>Lire cette demande en entier</summary>
            <x-comparaison :comparaison="$comparaison"/>
        </details>
    @endif
    @if ($ouverte && ($photoProposee['kind'] ?? null) === 'cover')
        <div id="cadrage-{{ $item->id }}" @class(['apercu-cadrage', 'en-hauteur' => $photoProposee['height'] > $photoProposee['width']])>
            @foreach (['ordinateur' => 'Sur la page, à l’ordinateur', 'telephone' => 'Sur la page, au téléphone'] as $ecran => $libelle)
                <figure class="cadrage-{{ $ecran }}">
                    <div><img src="{{ AdressesEcole::rubriqueApercu($site, $item, $mandat) }}" alt="" width="{{ $photoProposee['width'] }}" height="{{ $photoProposee['height'] }}"></div>
                    <figcaption class="indication">{{ $libelle }}</figcaption>
                </figure>
            @endforeach
        </div>
    @endif
    @if (! $mandat && $ouverte && $photoProposee && MasquerPhoto::permis($acteur, $item))
        <x-masques :item="$item" :site="$site" :depuis-file="$depuisFile"/>
    @endif
    @if (! $mandat && isset($item->evidence['droit']))
        <p class="indication">Gardé en privé : {{ ContenuRubrique::DROITS_PHOTO[$item->evidence['droit']] ?? $item->evidence['droit'] }} · {{ $item->evidence['source'] }}</p>
    @endif
    @if (! $mandat && $assistee && isset($item->evidence['provenance']['source_reference']))
        <p class="indication">Gardé en privé : {{ $item->evidence['provenance']['source_label'] ?? $item->evidence['provenance']['source_reference'] }}</p>
    @endif
    @if (! $mandat && $ouverte)<x-alerte-enseigne :item="$item"/>@endif
    @foreach ($item->echanges((bool) $mandat) as $echange)
        <p><strong>{{ ['preciser' => 'Précision demandée', 'repondre' => 'Réponse', 'refuser' => $assistee ? 'Raison du refus' : 'Motif du refus'][$echange['geste']] ?? 'Échange' }}</strong><br>{{ $echange['texte'] }}</p>
    @endforeach

    @if ($mandat)
        @if ($item->status === 'a_confirmer')
            <x-reponse-ecole :item="$item" :action="$action" :conflit="$conflit" :autorise="$peutRepondre"/>
        @endif
        @if ($item->status === 'precision' && ! $conflit)
            <form method="post" action="{{ $action }}">
                @csrf
                <input type="hidden" name="geste" value="repondre">
                <input type="hidden" name="revision" value="{{ $item->revision }}">
                <label>Réponse à NTanova <textarea name="message" required maxlength="500">{{ $ecrit['repondre'] ?? '' }}</textarea></label>
                <label><input type="checkbox" name="confirmation" value="1" required> Je confirme cette demande au nom de l’établissement.</label>
                <button type="submit">Répondre</button>
            </form>
        @endif
        @if ($participe && in_array($item->status, CampusSectionProposal::EN_COURS, true))
            <form method="post" action="{{ $action }}">
                @csrf
                <input type="hidden" name="geste" value="annuler">
                <input type="hidden" name="revision" value="{{ $item->revision }}">
                <button type="submit" value="retirer">{{ $assistee ? 'Retirer mon accord' : 'Retirer cette demande' }}</button>
            </form>
        @endif
    @else
        @if ($aTransmettre && ! $conflit)
            <p>Cette école a maintenant un compte : c’est elle qui confirme.</p>
            @if ($relecture && ($auteur || $decision))
                <form method="post" action="{{ $action }}">
                    @csrf
                    @if ($depuisFile)<input type="hidden" name="retour" value="index">@endif
                    <input type="hidden" name="geste" value="transmettre">
                    <input type="hidden" name="revision" value="{{ $item->revision }}">
                    <button type="submit">Envoyer à l’école</button>
                </form>
            @endif
        @endif
        @if ($peutPreciser)
            <form method="post" action="{{ $action }}">
                @csrf
                @if ($depuisFile)<input type="hidden" name="retour" value="index">@endif
                <input type="hidden" name="geste" value="preciser">
                <input type="hidden" name="revision" value="{{ $item->revision }}">
                <label>Précision demandée <input type="text" name="message" value="{{ $ecrit['preciser'] ?? '' }}" required maxlength="500"></label>
                <button type="submit" class="secondaire">Demander une précision</button>
            </form>
        @endif
        @if ($relecture && ! $item->membership_id && $item->author_id === $acteur->id && $item->status === 'precision' && ! $conflit)
            <form method="post" action="{{ $action }}">
                @csrf
                @if ($depuisFile)<input type="hidden" name="retour" value="index">@endif
                <input type="hidden" name="geste" value="repondre">
                <input type="hidden" name="revision" value="{{ $item->revision }}">
                <label>Réponse <input type="text" name="message" value="{{ $ecrit['repondre'] ?? '' }}" required maxlength="500"></label>
                <button type="submit">Répondre</button>
            </form>
        @endif
        @if ($decision && ! $participe && $item->status === 'envoyee' && ! $conflit && ! $aTransmettre)
            <form method="post" action="{{ $action }}">
                @csrf
                @if ($depuisFile)<input type="hidden" name="retour" value="index">@endif
                <input type="hidden" name="geste" value="approuver">
                <input type="hidden" name="revision" value="{{ $item->revision }}">
                <button type="submit">Approuver</button>
            </form>
        @endif
        @if ($peutRefuser)
            <form method="post" action="{{ $action }}">
                @csrf
                @if ($depuisFile)<input type="hidden" name="retour" value="index">@endif
                <input type="hidden" name="geste" value="refuser">
                <input type="hidden" name="revision" value="{{ $item->revision }}">
                <label>Motif du refus <input type="text" name="message" value="{{ $ecrit['refuser'] ?? '' }}" required maxlength="500"></label>
                <button type="submit" value="refuser">Refuser</button>
            </form>
        @endif
        @if ($publication && $item->publiablePar($acteur) && in_array($item->status, ['acceptee', 'confirmee'], true) && ! $conflit && ! $aTransmettre)
            <form method="post" action="{{ route('admin.rubriques.publier', [$site, $item]) }}" id="publier-{{ $item->id }}">
                @csrf
                <p><strong>{{ $item->status === 'confirmee' ? 'Confirmé par l’école' : 'Accepté' }}, pas encore en ligne.</strong></p>
                <input type="hidden" name="revision" value="{{ $item->revision }}">
                @unless ($retrait || $item->parEcole() || $assistee || app(ElementRubrique::class)->visiteSeule($item, $site))<x-avant-correction :site="$site"/>@endunless
                <button type="submit">Publier sur la page publique</button>
            </form>
        @endif
        @if ($aPublier)
            <form method="post" action="{{ route('admin.rubriques.publier-fondateur', [$site, $item]) }}">
                @csrf
                <input type="hidden" name="revision" value="{{ $item->revision }}">
                <input type="hidden" name="demande" value="{{ $item->id }}">
                @if ($photoProposee)
                    {{-- L'origine de la photo, déjà donnée, dit pourquoi elle paraît. --}}
                    <input type="hidden" name="motif" value="Photo : {{ $item->evidence['source'] ?? 'origine non notée' }}">
                    <label><input type="checkbox" name="confirmer" value="1" required> J’ai regardé la photo : aucun enfant ni personne reconnaissable, aucun numéro privé lisible.</label>
                @else
                    <label>{{ $retrait ? 'Pourquoi le retirer' : 'Pourquoi publier cette correction' }} (gardé en privé) <input type="text" name="motif" value="{{ $ecrit['publier'] ?? '' }}" required minlength="3" maxlength="500"></label>
                    <label><input type="checkbox" name="confirmer" value="1" required> Je confirme : {{ $retrait ? 'cela disparaît de la page publique.' : 'cette correction part sur la page publique.' }}</label>
                @endif
                @unless ($retrait || $item->parEcole() || $assistee || app(ElementRubrique::class)->visiteSeule($item, $site))<x-avant-correction :site="$site"/>@endunless
                <button type="submit" @if ($retrait) value="retirer" @endif>{{ $retrait ? 'Retirer de la page' : ($photoProposee ? 'Publier cette photo' : 'Publier cette correction') }}</button>
            </form>
        @endif
        @if ($avecLaPage)
            <p>{{ $photoProposee ? 'Cette photo' : 'Ce changement' }} paraîtra avec la première publication de la page. <a href="{{ route('admin.catalogue.publier.voir', $site) }}">Préparer la première publication</a></p>
        @endif
        @if ($peutAnnuler)
            <form method="post" action="{{ $action }}">
                @csrf
                @if ($depuisFile)<input type="hidden" name="retour" value="index">@endif
                <input type="hidden" name="geste" value="annuler">
                <input type="hidden" name="revision" value="{{ $item->revision }}">
                <button type="submit" value="retirer">Annuler</button>
            </form>
        @endif
    @endif
</article>
