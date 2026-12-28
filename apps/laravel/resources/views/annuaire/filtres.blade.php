@use('App\Actions\Recherche\Criteres')
@php
    // Les choix courts se cochent, à plusieurs s’il le faut ; les longues listes gardent leur menu.
    $aCocher = ['niveau', 'type', 'rythme'];
    $suite = array_diff_key(Criteres::FACETTES, array_flip($aCocher));
    $suiteOuverte = (bool) array_intersect_key($criteres->valeurs, [...$suite, 'rayon' => 1]);
    $aucun = array_fill_keys([...array_keys(Criteres::FACETTES), 'rayon', 'cadre'], null);
@endphp
{{-- À gauche sur un grand écran. Au téléphone, « Filtres » l’ouvre en panneau ; sans script, l’ancre le montre à sa place. --}}
<section class="filtres" id="filtres" aria-labelledby="titre-filtres" data-filtres>
    <div class="filtres-tete">
        <h2 id="titre-filtres">Affiner</h2>
        <a href="#resultats" class="filtres-fermer" data-annuler><x-public.icone nom="fermer"/><span class="hors-ecran">Fermer sans appliquer</span></a>
    </div>
    <div class="filtres-corps">
        @foreach($aCocher as $cle)
            @php($options = $filtres[$cle] + array_combine($criteres->choix($cle), $criteres->choix($cle)))
            <fieldset>
                <legend>{{ Criteres::FACETTES[$cle] }}</legend>
                @foreach($options as $code => $nom)
                    <label><input type="checkbox" form="recherche" name="{{ $cle }}" value="{{ $code }}" @checked(in_array((string)$code, $criteres->choix($cle), true))>{{ $nom }}</label>
                @endforeach
            </fieldset>
        @endforeach
        <details @if($suiteOuverte) open @endif>
            <summary>Lieu, diplôme, frais et distance</summary>
            @foreach($suite as $cle => $libelle)
                @php($valeurs = $criteres->choix($cle))
                @if($filtres[$cle] || $valeurs)
                    <label for="{{ $cle }}">{{ $libelle }}
                        <select id="{{ $cle }}" name="{{ $cle }}" form="recherche">
                            <option value="">Tous les choix</option>
                            @if(count($valeurs)>1 || ($valeurs && !isset($filtres[$cle][$valeurs[0]])))
                                <option value="{{ $criteres->valeur($cle) }}" selected>{{ implode(' ou ',array_map(fn ($v) => $filtres[$cle][$v] ?? $v,$valeurs)) }}</option>
                            @endif
                            @foreach($filtres[$cle] as $code=>$nom)
                                <option value="{{ $code }}" @selected($criteres->valeur($cle)===(string)$code)>{{ $nom }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
            @endforeach
            <label for="rayon">Autour de moi
                <select id="rayon" name="rayon" form="recherche">
                    <option value="">Sans limite de distance</option>
                    @foreach([1,3,10] as $km)<option value="{{ $km*1000 }}" @selected((int)$criteres->valeur('rayon')===$km*1000)>{{ $km }} km à vol d’oiseau</option>@endforeach
                </select>
            </label>
        </details>
    </div>
    <div class="filtres-pied">
        <a class="lien-icone" data-sans-rayon href="{{ $criteres->affiner($aucun) }}">Effacer</a>
        <button class="bouton" type="submit" form="recherche">Appliquer</button>
    </div>
</section>
