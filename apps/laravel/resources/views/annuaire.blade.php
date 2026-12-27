@use('App\Actions\Recherche\Criteres')
@php
    $carte = $criteres->carte();
    $choix = array_intersect_key($criteres->valeurs, Criteres::FACETTES);
    $actifs = count($choix) + (int)(bool)$criteres->valeur('cadre');
    $gps = $criteres->valeur('rayon') || $criteres->valeur('tri')==='proches';
    $assets = ['resources/css/annuaire.css','resources/js/recherche.js'];
    if ($carte || $gps) $assets[]='resources/js/carte.js';
@endphp
<x-public.page :titre="$titre" :description="$description" rubrique="ecoles" :canonique="$canonique" :indexable="$indexable" :assets="$assets">
    <div class="cadre annuaire" data-origine="{{ $criteres->lien(['page'=>$sites->currentPage()>1?$sites->currentPage():null]) }}">
        <h1>Écoles et formations</h1>
        @if($carte)
            <details class="modifier-carte">
                <summary>Modifier la recherche{{ $criteres->valeur('q')?' · '.$criteres->valeur('q'):'' }}{{ $criteres->valeur('ou')?' · '.$criteres->valeur('ou'):'' }}</summary>
        @endif
        <form action="{{ route('annuaire') }}/" role="search" method="get" data-recherche>
            <x-public.champs :criteres="$criteres">
                @foreach(array_unique([...array_values($filtres['ville']),...array_values($filtres['arrondissement'])]) as $lieu)
                    <option value="{{ $lieu }}"></option>
                @endforeach
            </x-public.champs>
            @if($carte)<input type="hidden" name="vue" value="carte">@endif
            @if($criteres->valeur('cadre'))<input type="hidden" name="cadre" value="{{ $criteres->valeur('cadre') }}">@endif
            <details class="filtres">
                <summary><x-public.icone nom="filtre"/>Filtres{{ $actifs ? ' ('.$actifs.')' : '' }}</summary>
                <div class="filtres-liste">
                    @foreach(Criteres::FACETTES as $cle=>$libelle)
                        @php($valeurs = $criteres->choix($cle))
                        @if($filtres[$cle] || $valeurs)
                            <label for="{{ $cle }}">{{ $libelle }}
                                <select id="{{ $cle }}" name="{{ $cle }}">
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
                    <label for="tri">Trier par
                        <select id="tri" name="tri">
                            @if($criteres->texte->mots)
                                <option value="">Pertinence</option>
                                <option value="recentes" @selected($criteres->valeur('tri')==='recentes')>Dernières mises à jour</option>
                            @else
                                <option value="">Dernières mises à jour</option>
                            @endif
                            <option value="nom" @selected($criteres->valeur('tri')==='nom')>Nom de l’établissement</option>
                            <option value="proches" @selected($criteres->valeur('tri')==='proches')>Distance</option>
                        </select>
                    </label>
                    <label for="rayon">Autour de moi
                        <select id="rayon" name="rayon">
                            <option value="">Sans limite de distance</option>
                            @foreach([1,3,10] as $km)<option value="{{ $km*1000 }}" @selected((int)$criteres->valeur('rayon')===$km*1000)>{{ $km }} km à vol d’oiseau</option>@endforeach
                        </select>
                    </label>
                    <button class="bouton" type="submit">Appliquer les filtres</button>
                </div>
            </details>
        </form>
        @if($carte)</details>@endif
        @if($choix)
            <div class="actions filtres-actifs">
                @foreach($choix as $cle=>$filtre)
                    @foreach($criteres->choix($cle) as $code)
                        @php($reste = implode(',',array_diff($criteres->choix($cle),[$code])))
                        <a href="{{ $criteres->lien([$cle=>$reste ?: null]) }}" class="lien-icone"><span class="hors-ecran">Retirer le filtre {{ Criteres::FACETTES[$cle] }}</span>{{ $filtres[$cle][$code] ?? $code }} <x-public.icone nom="fermer"/></a>
                    @endforeach
                @endforeach
            </div>
        @endif
        <div class="resultats">
            <h2 tabindex="-1" id="resultats">{{ $sites->total() }} {{ $sites->total()>1 ? 'résultats' : 'résultat' }}</h2>
            @if(Arr::except($criteres->valeurs,['vue','ecole']))<a class="lien-icone" href="{{ route('annuaire') }}/">Effacer les filtres</a>@endif
            <a class="bouton secondaire bascule" href="{{ $criteres->lien(['vue'=>$carte?null:'carte','ecole'=>null]) }}"><x-public.icone :nom="$carte?'liste':'carte'"/>{{ $carte?'Voir la liste':'Voir la carte' }}</a>
        </div>
        @if($lus !== $criteres)
            <p class="alerte actions" data-correction><span>Résultats pour <strong>{{ $lus->intitule() }}</strong></span> <a class="lien-icone" href="{{ $criteres->lien(['exact'=>1]) }}">Chercher exactement « {{ $criteres->intitule() }} »</a></p>
        @endif
        @if($criteres->valeur('cadre'))<a class="lien-icone" href="{{ $criteres->lien(['cadre'=>null]) }}">Retirer la zone de la carte <x-public.icone nom="fermer"/></a>@endif
        @if($criteres->valeur('rayon') || $criteres->valeur('tri')==='proches')
            <p class="alerte" data-attente-gps>Distances non calculées. La liste présente tous les résultats tant que votre position manque.</p>
        @endif
        @if($criteres->texte->debut)
            <p class="alerte">Seuls les groupes dont chaque séance commence {{ $criteres->texte->strict?'après':'à partir de' }} {{ str_replace(':',' h ',$criteres->texte->debut) }} sont retenus. Demandez si une place est disponible.</p>
            <a class="lien-icone" href="{{ $criteres->lien(['q'=>implode(' ',$criteres->texte->termes)]) }}">Voir aussi tous les cours de cette recherche (sans limite d’heure)</a>
        @endif
        @if($criteres->valeur('frais'))<p class="note">Le filtre compare le montant mensuel le plus bas indiqué pour chaque site. Consultez la classe, l’année et les frais annexes sur sa page.</p>@endif
        @if(($carte || $gps) && $sites->total())
            @include('annuaire.carte')
        @endif
        <div class="grille-annuaire" data-liste>
            @forelse($sites as $site)
                @include('annuaire.resultat', ['criteres'=>$lus])
            @empty
                <section class="aucun panneau">
                    <h2>Aucune page ne correspond à cette recherche.</h2>
                    @if($possibles)
                        <p>Vouliez-vous dire :</p>
                        <div class="actions" data-vouliez-vous>
                            @foreach($possibles as $possible)
                                <a class="bouton" href="{{ $possible->lien() }}">{{ $possible->intitule() }}</a>
                            @endforeach
                        </div>
                    @endif
                    <p>Un établissement peut manquer dans l’annuaire. {{ $villes ? 'Essayez un autre mot ou commencez par une ville.' : 'Essayez un autre nom ou élargissez la zone.' }}</p>
                    <div class="actions">
                        @foreach($pistes as $libelle=>$lien)
                            <a class="bouton secondaire" href="{{ $lien }}">{{ $libelle }}</a>
                        @endforeach
                        @foreach($villes as $ville)
                            <a class="bouton secondaire" href="{{ $ville['lien'] }}">{{ $ville['nom'] }}</a>
                        @endforeach
                        <a class="lien-icone" href="{{ route('annuaire') }}/">Voir tout l’annuaire</a>
                    </div>
                </section>
            @endforelse
        </div>
        {{ $sites->links('annuaire.pagination') }}
        @if($autres->isNotEmpty())
            <section data-autres-resultats>
                <h2>Autres résultats</h2>
                <p>Ces formations bilingues mentionnent la langue recherchée. Vérifiez le contenu du cursus.</p>
                <div class="grille-annuaire">
                    @foreach($autres as $site)@include('annuaire.resultat', ['criteres'=>$lus])@endforeach
                </div>
            </section>
        @endif
        <nav class="suite actions" aria-label="Autres démarches">
            <a href="/villes/">Villes et quartiers</a>
            <a href="/contribuer/?type=manque">Signaler une école absente</a>
            @if(config('espaces.hotes'))<a href="{{ route('ecole.entree') }}">Accéder à mon école</a>@endif
        </nav>
    </div>
</x-public.page>
