@use('App\Actions\Pages\BrouillonDeFrais')
@use('App\Actions\Pages\FraisPublics')
@use('App\Support\AdressesEcole')
{{-- Les prix d'une école : la liste d'abord, puis un seul prix par écran. « tarifs » voyage dans le formulaire, l'envoi les contrôle tous. --}}
@php
    $ici = fn (array $ajout = []): string => request()->fullUrlWithQuery(['prix' => null, 'copier' => null, ...$ajout]);
    $action = AdressesEcole::fraisPreparer($site, $mandat);
    $pris = array_map(fn (array $t): string => ($t['cycle'] ?? '').'|'.($t['classe'] ?? ''), $tarifs);
@endphp
@if ($ouvert !== null)
    @php
        $actuel = $tarifs[$ouvert] ?? null;
        $dernier = $tarifs[array_key_last($tarifs) ?? 0] ?? [];
        // Un nouveau prix garde l'année et la période du précédent : c'est presque toujours les mêmes.
        $depart = $actuel ?? ['annee' => $dernier['annee'] ?? BrouillonDeFrais::annee(), 'periode' => $dernier['periode'] ?? 'mois', 'mode' => 'exact'];
        $cle = $actuel ? ($actuel['cycle'] ?? '').'|'.($actuel['classe'] ?? '') : null;
        $depart += ['choix' => $cle === null ? (count($choix) === 1 ? array_key_first($choix) : null) : (isset($choix[$cle]) ? $cle : BrouillonDeFrais::AUTRE),
            'autre_cycle' => $actuel['cycle'] ?? null, 'autre_classe' => $cle !== null && ! isset($choix[$cle]) ? $actuel['classe'] ?? null : null];
        $lire = function (string $champ) use ($depart): ?string {
            $valeur = session()->hasOldInput('prix') ? old('prix.'.$champ) : ($depart[$champ] ?? null);

            return is_scalar($valeur) ? (string) $valeur : null;
        };
        $somme = fn (string $champ): ?string => ctype_digit((string) $lire($champ)) ? number_format((int) $lire($champ), 0, ',', ' ') : $lire($champ);
        $enPlus = ['maximum', 'mois', 'inscription', 'reinscription', 'cantine', 'periode_cantine', 'conditions'];
    @endphp
    <form class="un-prix" method="post" action="{{ $action }}" aria-labelledby="titre-prix">
        @csrf
        <h2 id="titre-prix">{{ $actuel ? 'Changer ce prix' : ($tarifs ? 'Un autre prix' : 'Votre premier prix') }}</h2>
        <x-champs-caches nom="tarifs" :valeurs="$tarifs"/>
        <input type="hidden" name="rang" value="{{ $ouvert }}">
        <label for="prix-choix">Pour quel cours ou quelle classe ?</label>
        <select id="prix-choix" name="prix[choix]" required data-choix-prix>
            <option value="">Choisir</option>
            @foreach ($choix as $valeur => $libelle)
                <option value="{{ $valeur }}" @selected($lire('choix') === $valeur)>{{ $libelle }}</option>
            @endforeach
            <option value="{{ BrouillonDeFrais::AUTRE }}" @selected($lire('choix') === BrouillonDeFrais::AUTRE || $choix === [])>Une autre classe ou un autre cours</option>
        </select>
        <x-erreur champ="prix.choix" viser/>
        <div class="si-autre">
            <label for="prix-classe">Son nom</label>
            <input id="prix-classe" name="prix[autre_classe]" maxlength="40" value="{{ $lire('autre_classe') }}" placeholder="CM2">
            <x-erreur champ="prix.autre_classe" viser/>
            @if (count($cycles) !== 1)
                <label for="prix-cycle">Son niveau</label>
                <select id="prix-cycle" name="prix[autre_cycle]">
                    <option value="">Choisir</option>
                    @foreach ($cycles ? array_intersect_key(FraisPublics::CYCLES, array_flip($cycles)) : FraisPublics::CYCLES as $valeur => $libelle)
                        <option value="{{ $valeur }}" @selected($lire('autre_cycle') === $valeur)>{{ $libelle }}</option>
                    @endforeach
                </select>
                <x-erreur champ="prix.autre_cycle" viser/>
            @endif
        </div>
        <label for="prix-montant">Prix, en FCFA</label>
        <input id="prix-montant" class="montant" name="prix[montant]" inputmode="numeric" autocomplete="off" maxlength="16" required value="{{ $somme('montant') }}" placeholder="15 000">
        <x-erreur champ="prix.montant" viser/>
        <fieldset class="periodes">
            <legend>Ce prix est payé</legend>
            @foreach (['mois' => 'Par mois', 'trimestre' => 'Par trimestre', 'annee' => 'Par année', 'autre' => 'Autrement'] as $valeur => $libelle)
                <label><input type="radio" name="prix[periode]" value="{{ $valeur }}" required @checked($lire('periode') === $valeur)> {{ $libelle }}</label>
            @endforeach
        </fieldset>
        <x-erreur champ="prix.periode" viser/>
        <div class="si-autrement">
            <label for="prix-detail">Comment ?</label>
            <input id="prix-detail" name="prix[detail]" maxlength="80" value="{{ $lire('detail') }}" placeholder="pour les 4 mois de cours">
            <x-erreur champ="prix.detail" viser/>
        </div>
        <label for="prix-annee">Année scolaire</label>
        <input id="prix-annee" name="prix[annee]" maxlength="30" required value="{{ $lire('annee') }}">
        <x-erreur champ="prix.annee" viser/>
        <details @if ($lire('mode') !== 'exact' || collect($enPlus)->contains(fn (string $champ): bool => filled($lire($champ)) || $errors->has('prix.'.$champ))) open @endif>
            <summary>Inscription, cantine, prix variable (facultatif)</summary>
            <label for="prix-inscription">Inscription, en FCFA</label>
            <input id="prix-inscription" class="montant" name="prix[inscription]" inputmode="numeric" autocomplete="off" maxlength="16" value="{{ $somme('inscription') }}">
            <x-erreur champ="prix.inscription" viser/>
            <label for="prix-reinscription">Réinscription, en FCFA</label>
            <input id="prix-reinscription" class="montant" name="prix[reinscription]" inputmode="numeric" autocomplete="off" maxlength="16" value="{{ $somme('reinscription') }}">
            <x-erreur champ="prix.reinscription" viser/>
            <label for="prix-cantine">Cantine, en FCFA</label>
            <input id="prix-cantine" class="montant" name="prix[cantine]" inputmode="numeric" autocomplete="off" maxlength="16" value="{{ $somme('cantine') }}">
            <x-erreur champ="prix.cantine" viser/>
            <label for="prix-periode-cantine">La cantine se paie</label>
            <select id="prix-periode-cantine" name="prix[periode_cantine]">
                <option value="">Choisir, s’il y a une cantine</option>
                @foreach (FraisPublics::CANTINE as $valeur => $libelle)
                    <option value="{{ $valeur }}" @selected($lire('periode_cantine') === $valeur)>Par {{ $libelle }}</option>
                @endforeach
            </select>
            <x-erreur champ="prix.periode_cantine" viser/>
            <label for="prix-mode">Le prix écrit plus haut est</label>
            <select id="prix-mode" name="prix[mode]">
                @foreach (['exact' => 'Le prix exact', 'minimum' => 'Le prix le plus bas (« à partir de »)', 'fourchette' => 'Le plus bas de deux prix'] as $valeur => $libelle)
                    <option value="{{ $valeur }}" @selected($lire('mode') === $valeur)>{{ $libelle }}</option>
                @endforeach
            </select>
            <x-erreur champ="prix.mode" viser/>
            <div class="si-fourchette">
                <label for="prix-maximum">Le prix le plus haut, en FCFA</label>
                <input id="prix-maximum" class="montant" name="prix[maximum]" inputmode="numeric" autocomplete="off" maxlength="16" value="{{ $somme('maximum') }}">
                <x-erreur champ="prix.maximum" viser/>
            </div>
            <label for="prix-mois">Nombre de mois payés dans l’année, si le prix est par mois</label>
            <input id="prix-mois" name="prix[mois]" type="number" inputmode="numeric" min="1" max="12" value="{{ $lire('mois') }}">
            <x-erreur champ="prix.mois" viser/>
            <label for="prix-conditions">Ce que les familles doivent savoir</label>
            <textarea id="prix-conditions" name="prix[conditions]" maxlength="300" rows="2" placeholder="Livres non compris">{{ $lire('conditions') }}</textarea>
            <p class="indication">Visible sur votre page. Ne citez personne.</p>
            <x-erreur champ="prix.conditions" viser/>
        </details>
        <button name="geste" value="garder" data-patience="Un instant…">Voir le résumé</button>
        @if ($tarifs)<p><a class="lien-compte" href="{{ $ici() }}">Revenir à mes prix</a></p>@endif
    </form>
@elseif ($copie !== null)
    <form class="un-prix" method="post" action="{{ $action }}" aria-labelledby="titre-copie">
        @csrf
        <h2 id="titre-copie">Le même prix pour d’autres classes</h2>
        <p><strong>{{ BrouillonDeFrais::nom($tarifs[$copie]) }}</strong><br>{{ implode(' · ', BrouillonDeFrais::phrase($tarifs[$copie]) ?? []) }}</p>
        <x-champs-caches nom="tarifs" :valeurs="$tarifs"/>
        <input type="hidden" name="rang" value="{{ $copie }}">
        @if ($restants = array_diff_key($choix, array_flip($pris)))
            <fieldset class="periodes">
                <legend>Pour quelles classes ou quels cours ?</legend>
                @foreach ($restants as $valeur => $libelle)
                    <label><input type="checkbox" name="classes[]" value="{{ $valeur }}" @checked(in_array($valeur, (array) old('classes'), true))> {{ $libelle }}</label>
                @endforeach
            </fieldset>
        @endif
        <x-erreur champ="classes" viser/>
        <label for="autres-classes">{{ $restants ? 'D’autres classes' : 'Leurs noms' }}, séparées par une virgule</label>
        <input id="autres-classes" name="autres_classes" maxlength="400" value="{{ old('autres_classes') }}" placeholder="CE1, CE2">
        <x-erreur champ="autres_classes" viser/>
        <button name="geste" value="copier" data-patience="Un instant…">Copier ce prix</button>
        <p><a class="lien-compte" href="{{ $ici() }}">Revenir à mes prix</a></p>
    </form>
@else
    <section id="mes-prix" aria-labelledby="titre-mes-prix">
        <h2 id="titre-mes-prix">{{ $change ? 'Ce que les familles liront' : 'Changer vos prix' }}</h2>
        <x-erreur champ="tarifs" viser/>
        <form class="mes-prix" method="post" action="{{ $action }}">
        @csrf
        <x-champs-caches nom="tarifs" :valeurs="$tarifs"/>
        <ul class="liste-prix">
            @foreach ($tarifs as $rang => $tarif)
                <li>
                    <h3>{{ BrouillonDeFrais::nom($tarif) }}</h3>
                    @if ($phrase = BrouillonDeFrais::phrase($tarif))
                        <p class="prix-dit">{{ $phrase[1] }}</p>
                        <p class="indication">{{ implode(' · ', [$phrase[0], ...array_slice($phrase, 2)]) }}</p>
                    @else
                        <p class="erreur">Il manque quelque chose à ce prix. Touchez « Changer ».</p>
                    @endif
                    @foreach ($errors->get('tarifs.'.$rang.'.*') as $messages)
                        <p class="erreur" role="alert">{{ $messages[0] }}</p>
                    @endforeach
                    <div class="gestes-prix">
                        <a href="{{ $ici(['prix' => $rang + 1]) }}">Changer</a>
                        @if ($phrase && count($tarifs) < BrouillonDeFrais::MAXIMUM)<a href="{{ $ici(['copier' => $rang + 1]) }}">Copier pour d’autres</a>@endif
                        <button class="secondaire" name="oter" value="{{ $rang }}" data-patience="Un instant…">Ôter</button>
                    </div>
                </li>
            @endforeach
        </ul>
        </form>
        @if (count($tarifs) < BrouillonDeFrais::MAXIMUM)
            <p><x-ui.bouton href="{{ $ici(['prix' => 'nouveau']) }}" second>Ajouter un prix</x-ui.bouton></p>
        @endif
        @if ($change && $tarifs)
            <form method="post" action="{{ AdressesEcole::accordsDonner($site, \App\Enums\RubriquePublique::Frais, $mandat) }}" aria-labelledby="titre-envoi">
                @csrf
                <h2 id="titre-envoi">Envoyer à NTanova</h2>
                <p>{{ $enLigne || $ancienne ? 'Cette liste remplacera tous les prix de votre page, après vérification.' : 'NTanova vérifie, puis ces prix paraissent sur votre page.' }}</p>
                <input type="hidden" name="preuve" value="{{ $preuve }}">
                <x-champs-caches nom="tarifs" :valeurs="$tarifs"/>
                <details @if ($errors->has('fin')) open @endif>
                    <summary>Arrêter de montrer ces prix à une date (facultatif)</summary>
                    <label for="fin">Dernier jour sur votre page</label>
                    <input id="fin" name="fin" type="date" min="{{ now('Africa/Brazzaville')->toDateString() }}" value="{{ old('fin') }}">
                    <x-erreur champ="fin" viser/>
                </details>
                <label><input type="checkbox" name="accord" value="1" required> J’autorise NTanova à publier ces prix pour {{ $pourQui }}, au nom de l’établissement.</label>
                <x-erreur champ="accord" viser/>
                <button>Envoyer ces prix</button>
            </form>
            <form method="post" action="{{ $action }}">
                @csrf
                <button class="secondaire" name="geste" value="abandonner" data-patience="Un instant…">Tout abandonner</button>
            </form>
        @endif
    </section>
@endif
