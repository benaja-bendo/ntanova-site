@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Support\Demandes\Place')
@use('App\Actions\Rubriques\ContenuRubrique')
@use('App\Enums\RubriquePublique')
@use('App\Support\Enseignement')
@php
    $frais = $rubrique === RubriquePublique::Frais;
    $autre = $frais ? RubriquePublique::Telephone : RubriquePublique::Frais;
    $jour = now('Africa/Brazzaville')->toDateString();
    $saisi = fn (string $champ) => is_scalar($saisie[$champ] ?? null) ? (string) $saisie[$champ] : null;
    $tarifs = is_array($saisie['tarifs'] ?? null) && $saisie['tarifs'] !== [] ? array_values($saisie['tarifs']) : [[]];
    $notee = $attente?->note() ? $attente : null;
    $peutSaisir = $peutNoter && $obstacle === null && ($attente === null || ($notee && $notee->confirmed_at === null));
    $revient = old('preuve') !== null;
    $desaccord = DesaccordOuvert::estLaRaison($obstacle);
@endphp
<x-mise-en-page :titre="'Accord de l’école · '.($frais ? 'Prix' : 'Numéro public')" :retour="Place::retour(route('admin.accords'), 'Accords de publication')">
    <nav aria-label="Autour de cet accord">
        <a href="{{ Place::garder(route('admin.accords.site', [$site, $autre])) }}">{{ $frais ? 'Numéro public' : 'Prix' }} de cette école</a>
        @if ($site->publication === \App\Enums\Publication::Publiee && $site->public_number)
            <a href="{{ $site->adressePublique() }}/">Voir la page publique</a>
        @endif
    </nav>
    <p class="contexte">
        <strong>{{ $site->institution->name }}</strong> · {{ $site->nomEtVille() }}
        · {{ $site->public_number ? 'nº '.$site->public_number : 'Brouillon (non publié)' }}
    </p>

    @if ($obstacle && ! $attente)
        <x-ui.message><x-raison :phrase="$obstacle" :ecole="$site->institution_id"/></x-ui.message>
    @endif

    @if ($attente && ! $notee)
        <x-ui.bloc>
            <h2>Un accord donné par l’école attend déjà</h2>
            <x-version-accord :item="$attente" :desaccord="$desaccord"/>
            <p><a class="lien-compte" href="{{ route('admin.accords') }}">Le traiter dans les accords de publication</a></p>
        </x-ui.bloc>
    @elseif ($notee)
        <x-ui.bloc aria-labelledby="titre-apercu">
            <h2 id="titre-apercu">Ce que verront les familles</h2>
            <p><x-ui.etat :ton="$notee->pastille()">{{ ! $desaccord && $aUnCompte && $notee->attendEcole() ? \App\Support\Demandes\MotsDEtat::mot('a_confirmer', false) : DesaccordOuvert::etatPourNtanova($notee, $desaccord) }}</x-ui.etat></p>
            @if ($comparaison)
                <x-comparaison :comparaison="$comparaison" :niveau="3"/>
            @endif
            @if ($obstaclePublication)
                <x-ui.message><x-raison :phrase="$obstaclePublication" :ecole="$site->institution_id"/></x-ui.message>
            @elseif ($peutPublier)
                <form method="post" action="{{ Place::garder(route('admin.accords.traiter', $notee)) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $notee->revision }}">
                    <button name="geste" value="publier">Publier</button>
                </form>
            @endif
            @if ($peutNoter)
                <h3>Gardé en privé</h3>
                <p class="indication">Ces lignes ne paraissent jamais sur la page. L’école verra seulement la date, la fonction et le moyen.</p>
                <dl>
                    <div><dt>Jour de l’accord</dt><dd>{{ Enseignement::date($notee->jour()) }}</dd></div>
                    <div><dt>Donné par</dt><dd>{{ ContenuRubrique::FONCTIONS_ACCORD[$notee->evidence['fonction']] ?? 'Non précisé' }}</dd></div>
                    <div><dt>Moyen</dt><dd>{{ ContenuRubrique::CANAUX_ACCORD[$notee->evidence['canal']] ?? 'Non précisé' }}</dd></div>
                    <div><dt>Nom</dt><dd>{{ $notee->evidence['nom'] ?? 'Non noté' }}</dd></div>
                    <div><dt>Preuve ou détail</dt><dd class="comparaison-texte">{{ $notee->evidence['trace'] ?? 'Non noté' }}</dd></div>
                </dl>
                @if ($notee->confirmed_at === null)
                    <form method="post" action="{{ Place::garder(route('admin.accords.traiter', $notee)) }}">
                        @csrf
                        <input type="hidden" name="revision" value="{{ $notee->revision }}">
                        <button name="geste" value="annuler" class="secondaire">Annuler cet accord</button>
                    </form>
                @endif
            @endif
            @if ($notee->confirmed_at)
                <x-retirer-accord :item="$notee"/>
            @endif
        </x-ui.bloc>
    @endif

    {{-- Rien n'attend : ce qui est en ligne, et son retrait, passent avant le long formulaire. --}}
    @if ($enLigne && ! $attente)
        <x-accord-en-ligne :item="$enLigne" :partout="$enseigneIdentique" :masque="$masque"/>
    @endif
    @if ($ancienne && ! $attente)
        <x-ancienne-en-ligne :ancienne="$ancienne" :site="$site" :rubrique="$rubrique" :a-un-compte="$aUnCompte" :site-a-nommer="$siteANommer" :masque="$ancienneMasquee"/>
    @endif

    @if ($peutSaisir)
        @if ($notee)
            <details id="corriger" @if ($revient) open @endif>
                <summary>Corriger cet accord avant de publier</summary>
        @else
            <h2>Noter l’accord de l’école</h2>
        @endif
        <p>Note ce que l’école t’a dit, rien de plus. Rien ne paraît encore : tu reliras la page avant de publier.</p>
        @if ($frais)
            <p>Cette grille remplacera tous les prix affichés pour ce site.</p>
            @if ($grilleEnLigne && ! $notee && request('base') !== 'enligne')
                <p><x-ui.bouton href="{{ Place::garder(route('admin.accords.site', [$site, $rubrique, 'base' => 'enligne'])) }}" second>Repartir des prix en ligne</x-ui.bouton></p>
            @endif
        @endif
        <form method="post" action="{{ Place::garder(route('admin.accords.noter', [$site, $rubrique])) }}">
            @csrf
            <input type="hidden" name="preuve" value="{{ $preuve }}">
            @if ($frais)
                {{-- La touche Entrée active le premier bouton du formulaire, même caché : que ce soit celui qui enregistre. --}}
                <button hidden>Enregistrer</button>
                @foreach ($tarifs as $rang => $tarif)
                    <x-tarif :index="$rang" :valeurs="is_array($tarif) ? $tarif : []"/>
                @endforeach
                <p>
                    @if (count($tarifs) < 60)<button name="geste" value="ajouter" class="secondaire" formnovalidate>Ajouter un tarif</button>@endif
                    @if (count($tarifs) > 1)<button name="geste" value="enlever" class="secondaire" formnovalidate>Enlever le dernier tarif</button>@endif
                </p>
            @else
                <label for="numero">Numéro donné par l’école (obligatoire)</label>
                <input id="numero" type="tel" name="numero" maxlength="32" required value="{{ $notee && ! $revient ? \App\Support\TelephoneCongo::lisible($saisi('numero')) : $saisi('numero') }}" placeholder="+242 …">
                <x-erreur champ="numero" viser/>
                <p class="indication">Un numéro de l’établissement, jamais un numéro personnel. Pour le Congo : +242 puis neuf chiffres.</p>
            @endif
            <label for="fin">Dernier jour de publication autorisé (facultatif)</label>
            <input id="fin" type="date" name="fin" min="{{ $jour }}" value="{{ $saisi('fin') }}">
            <x-erreur champ="fin" viser/>
            <fieldset class="dossier">
                <legend>L’accord de l’école (gardé en privé)</legend>
                <label for="accord_le">Jour où l’école a dit oui (obligatoire)</label>
                <input id="accord_le" type="date" name="accord_le" max="{{ $jour }}" value="{{ $saisi('accord_le') }}" required>
                <x-erreur champ="accord_le" viser/>
                <p class="indication">Seule cette date paraît sur la page.</p>
                <label for="accord_qui">Qui l’a dit (obligatoire)</label>
                <select id="accord_qui" name="accord_qui" required>
                    <option value="">Choisir</option>
                    @foreach (ContenuRubrique::FONCTIONS_ACCORD as $cle => $libelle)
                        <option value="{{ $cle }}" @selected($saisi('accord_qui') === $cle)>{{ $libelle }}</option>
                    @endforeach
                </select>
                <x-erreur champ="accord_qui" viser/>
                <label for="accord_canal">Par quel moyen (obligatoire)</label>
                <select id="accord_canal" name="accord_canal" required>
                    <option value="">Choisir</option>
                    @foreach (ContenuRubrique::CANAUX_ACCORD as $cle => $libelle)
                        <option value="{{ $cle }}" @selected($saisi('accord_canal') === $cle)>{{ $libelle }}</option>
                    @endforeach
                </select>
                <x-erreur champ="accord_canal" viser/>
                <label for="nom">Nom de la personne (facultatif)</label>
                <input id="nom" name="nom" maxlength="120" autocomplete="off" value="{{ $saisi('nom') }}">
                <x-erreur champ="nom" viser/>
                <label for="trace">Preuve ou détail utile (facultatif)</label>
                <textarea id="trace" name="trace" rows="2" maxlength="400">{{ $saisi('trace') }}</textarea>
                <x-erreur champ="trace" viser/>
                <label><input type="checkbox" name="accord" value="1" @checked($revient && $saisi('accord')) required> L’école autorise NTanova à montrer {{ $frais ? 'ces prix' : 'ce numéro' }} aux familles (obligatoire).</label>
                <x-erreur champ="accord" viser/>
            </fieldset>
            <button>Enregistrer et voir l’aperçu</button>
        </form>
        @if ($notee)
            </details>
        @endif
    @endif

    @if ($enLigne && $attente)
        <x-accord-en-ligne :item="$enLigne" :partout="$enseigneIdentique" :masque="$masque"/>
    @endif
    @if ($ancienne && $attente)
        <x-ancienne-en-ligne :ancienne="$ancienne" :site="$site" :rubrique="$rubrique" :a-un-compte="$aUnCompte" :site-a-nommer="$siteANommer" :masque="$ancienneMasquee"/>
    @endif

    @if ($anciens->isNotEmpty())
        <h2>Versions précédentes</h2>
        @foreach ($anciens as $item)
            <article class="dossier">
                <x-version-accord :item="$item"/>
                @if ($item->answer)<p>Raison : {{ $item->answer }}</p>@endif
            </article>
        @endforeach
        {{ $anciens->links() }}
    @endif
</x-mise-en-page>
