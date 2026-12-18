{{--
    L'accueil (src/pages/index.astro) : la promesse et la recherche « Quoi ? / Où ? », cinq repères (deux disponibles, trois
    en préparation, sans bouton), les mentions datées, S'orienter, les villes, les directions. Aucun script : la recherche est
    un formulaire qui ouvre « Les écoles », le reste des liens. Chaque nombre, ville et niveau vient du catalogue.
--}}
@use('App\Metier\Annuaire\Mention')
@use('App\Routing\PagesAstro')
<x-layouts.public
    titre="NTanova · Des repères pour choisir une école au Congo-Brazzaville"
    description="Cherchez une école au Congo-Brazzaville, de la maternelle au supérieur, par nom, formation ou lieu, puis lisez sa fiche : des informations datées, avec leur origine."
    :donnees="$donnees"
    type-og="website"
    feuille="accueil"
>
    <section class="heros sur-marque" aria-labelledby="titre-accueil">
        <div class="cadre heros-grille">
            <div class="heros-texte">
                <p class="heros-surtitre">Congo-Brazzaville<span class="seulement-large"> · de la maternelle au supérieur</span></p>
                <h1 id="titre-accueil">Des <span class="heros-accent">repères</span> pour choisir une école.</h1>
                <p class="heros-chapeau">Cherchez une école, puis lisez sa fiche&nbsp;: des informations datées, avec leur origine.</p>
                <x-recherche-accueil />
                <div class="heros-raccourcis">
                    <a class="lien-clair lien-autour" href="{{ route('ecoles.index', ['autour' => 3], false) }}"><x-icone nom="cible" />Autour de moi</a>
                    @if ($niveaux !== [])
                        <nav class="heros-niveaux" aria-label="Chercher par niveau">
                            <span class="heros-niveaux-titre">Par niveau&nbsp;:</span>
                            @foreach ($niveaux as $niveau)
                                <a class="lien-clair" href="{{ route('ecoles.index', ['niveau' => $niveau->lettre], false) }}">{{ $niveau->mot }}</a>
                            @endforeach
                        </nav>
                    @endif
                </div>
                <a class="heros-orienter" href="{{ PagesAstro::ORIENTER }}">
                    <span class="heros-orienter-rond" aria-hidden="true"><x-icone nom="boussole" /></span>
                    <span class="heros-orienter-texte"><span>Pas encore d’école en tête&nbsp;?</span><b>S’orienter selon votre situation</b></span>
                </a>
            </div>
            <x-dessin-congo :carte="$carte" :jour="$jour->jourEtMois()" />
        </div>
    </section>

    <section class="cadre bloc-accueil" aria-labelledby="titre-reperes">
        <div class="bloc-tete">
            <h2 id="titre-reperes">Cinq repères sur votre chemin</h2>
            <p class="bloc-chapeau">Deux services sont disponibles. Trois sont en préparation.</p>
        </div>
        <div class="reperes">
            <section class="reperes-groupe" aria-labelledby="titre-disponibles">
                <h3 class="etat-groupe etat-disponible" id="titre-disponibles"><x-icone nom="coche" />Disponible</h3>
                <ul class="reperes-liste">
                    <li class="repere">
                        <img src="/dessins/repere-trouver.svg" alt="" width="240" height="184" loading="lazy">
                        <h4>Trouver une école</h4>
                        <p>Par nom, quartier ou niveau, ou autour de vous.</p>
                        <a class="bouton bouton-secondaire repere-action" href="{{ route('ecoles.index', absolute: false) }}">{{ $accueil->voirLesEcoles() }}</a>
                    </li>
                    <li class="repere">
                        <img src="/dessins/repere-fiche.svg" alt="" width="240" height="184" loading="lazy">
                        <h4>Consulter une fiche</h4>
                        <p>Niveaux, repère, photo, mentions datées. Le numéro, s’il est publié.</p>
                        <a class="bouton bouton-secondaire repere-action" href="{{ PagesAstro::DEMONSTRATION }}">Fiche de démonstration</a>
                    </li>
                </ul>
            </section>
            <section class="reperes-groupe" aria-labelledby="titre-preparation">
                <h3 class="etat-groupe etat-preparation" id="titre-preparation"><span class="etat-cercle" aria-hidden="true"></span>En préparation</h3>
                <ul class="reperes-liste reperes-liste-trois">
                    <li class="repere repere-prepare">
                        <img src="/dessins/repere-echanger.svg" alt="" width="240" height="184" loading="lazy">
                        <h4>Échanger sur NTanova</h4>
                        <p>Écrire à l’école et lire sa réponse ici.</p>
                        <p class="repere-note">Aujourd’hui&nbsp;: on appelle l’école.</p>
                    </li>
                    <li class="repere repere-prepare">
                        <img src="/dessins/repere-demande.svg" alt="" width="240" height="184" loading="lazy">
                        <h4>Transmettre une demande</h4>
                        <p>Une demande et ses pièces, envoyées à l’école.</p>
                        <p class="repere-note">Selon l’établissement.</p>
                    </li>
                    <li class="repere repere-prepare">
                        <img src="/dessins/repere-suivre.svg" alt="" width="240" height="184" loading="lazy">
                        <h4>Suivre ses démarches</h4>
                        <p>Vos demandes, les réponses et les dates.</p>
                        <p class="repere-note">Selon l’établissement.</p>
                    </li>
                </ul>
            </section>
        </div>
        <p class="reperes-pied">Pour joindre une école aujourd’hui&nbsp;: son numéro, quand il est publié sur sa fiche. Les démarches en ligne dépendront de la participation de l’établissement.</p>
    </section>

    <section class="bande-accueil" aria-labelledby="titre-mentions">
        <div class="cadre mentions-grille">
            <div class="mentions-texte">
                <h2 id="titre-mentions">Des informations datées, avec leur origine</h2>
                <ul class="mentions">
                    @foreach (Mention::cases() as $mention)
                        <li><x-mention-datee :mention="$mention" /><span>{{ $mention->sens() }}</span></li>
                    @endforeach
                </ul>
                <p class="texte-doux">Une fiche peut porter plusieurs mentions, chacune avec sa date.</p>
                <div class="mentions-liens">
                    <a class="lien-fort" href="{{ PagesAstro::DEMONSTRATION }}">Voir la fiche de démonstration<x-icone nom="suite" /></a>
                    <a class="lien-fort" href="{{ PagesAstro::MENTIONS }}">Fiabilité des informations<x-icone nom="suite" /></a>
                </div>
            </div>
            {{-- Un exemple, dit comme tel sur la ligne de son nom (règle du 17/11) : il ouvre la démonstration, jamais une fiche. --}}
            <a class="exemple" href="{{ PagesAstro::DEMONSTRATION }}" aria-label="École Les Manguiers, exemple : ouvrir la fiche de démonstration">
                <img src="/dessins/demo-facade.svg" alt="" width="240" height="150" loading="lazy">
                <span class="exemple-corps">
                    <span class="exemple-nom"><b>École Les <span class="nom-exemple-fin">Manguiers <span class="etiquette-exemple">Exemple</span></span></b></span>
                    <span class="texte-doux">Primaire, collège · Privée</span>
                    <x-mention-datee :mention="Mention::Relevee" :jour="$exempleVuLe" />
                    <x-mention-datee :mention="Mention::Verifiee" :jour="$exempleConfirmeLe" />
                    <span class="exemple-frais">Frais · OUI de l’école le 18&nbsp;nov.&nbsp;2026</span>
                    <span class="texte-doux">L’itinéraire, le numéro s’il est publié, le partage.</span>
                </span>
            </a>
        </div>
    </section>

    @if ($profils !== [])
        <section class="cadre bloc-accueil" aria-labelledby="titre-orienter">
            <div class="orienter-grille">
                <div class="orienter-texte">
                    <div class="bloc-tete">
                        <h2 id="titre-orienter">S’orienter, à chaque étape</h2>
                        <p class="bloc-chapeau">Où en êtes-vous&nbsp;?</p>
                    </div>
                    <ul class="profils">
                        @foreach ($profils as $profil)
                            {{-- `niveau=M,P` : la virgule reste lisible, comme dans les liens du site Astro. --}}
                            <li><a class="profil" href="{{ route('ecoles.index', absolute: false) }}?{{ $profil->filtre }}={{ $profil->valeur }}"><span class="profil-texte"><b>{{ $profil->titre }}</b><span>{{ $profil->detail }}</span></span><span class="profil-compte">{{ $profil->compte() }}</span><x-icone nom="suite" /></a></li>
                        @endforeach
                    </ul>
                    <a class="lien-fort" href="{{ PagesAstro::ORIENTER }}">Le parcours scolaire, les activités, les domaines<x-icone nom="suite" /></a>
                </div>
                <div class="orienter-cote">
                    <img class="orienter-dessin" src="/dessins/orienter-carrefour.svg" alt="" width="300" height="240" loading="lazy">
                    <a class="activites-appel sur-marque" href="{{ PagesAstro::ACTIVITES }}">
                        <img src="/dessins/activite-reparer.svg" alt="" width="96" height="74" loading="lazy" decoding="async">
                        <span class="activites-appel-texte"><b>Pas d’idée de métier&nbsp;? Dites ce que vous aimez faire.</b><span>Six activités, sans compte&nbsp;: des pistes à explorer.</span></span>
                    </a>
                </div>
            </div>
        </section>
    @endif

    <section class="cadre bloc-accueil" aria-labelledby="titre-villes">
        <div class="bloc-tete">
            <h2 id="titre-villes">Par ville</h2>
        </div>
        @if ($villes !== [])
            <ul class="villes">
                @foreach ($villes as $ville)
                    <li>
                        <a class="ville" href="{{ PagesAstro::lieu($ville->slug) }}">
                            @if ($ville->dessin())
                                <img src="/dessins/{{ $ville->dessin() }}.svg" alt="" width="240" height="150" loading="lazy">
                            @else
                                <span class="ville-sans-dessin" aria-hidden="true"></span>
                            @endif
                            <span class="ville-texte"><b>{{ $ville->nom }}</b><span>{{ $ville->compte() }} au {{ $jour->jourEtMois() }}@if ($ville->puces !== []) · {{ $ville->arrondissementsCites() }}@endif</span></span>
                        </a>
                    </li>
                @endforeach
            </ul>
            <a class="lien-fort" href="{{ PagesAstro::VILLES }}">Voir toutes les villes<x-icone nom="suite" /></a>
        @else
            <p class="texte-doux">Les premières fiches arrivent au fil du relevé.</p>
        @endif
    </section>

    <section class="cadre bloc-accueil bloc-dernier" aria-labelledby="titre-directions">
        <div class="directions sur-marque">
            <div class="directions-texte">
                <p class="directions-surtitre">Pour les écoles</p>
                <h2 id="titre-directions">Vous dirigez une école&nbsp;? Retrouvez sa fiche.</h2>
                <p>Corrigez-la, confirmez vos frais, ajoutez vos photos&nbsp;: depuis sa fiche, sur Contact, ou avec le code de votre fiche de liaison.</p>
                <div class="directions-actions">
                    <a class="bouton bouton-accent" href="{{ PagesAstro::POUR_LES_ECOLES }}">Présenter mon école</a>
                    <p class="directions-prepare"><span class="etiquette-prepare">En préparation</span> <a href="{{ PagesAstro::OUTILS }}">Inscriptions, frais et reçus</a></p>
                </div>
            </div>
            <img class="directions-dessin" src="/dessins/ecole-directrice.svg" alt="" width="240" height="220" loading="lazy">
        </div>
        @if ($manque)
            <div class="manque">
                <p><b>Une école manque&nbsp;?</b><span>Dites-nous son nom et son quartier.</span></p>
                <a class="bouton bouton-secondaire" href="{{ $manque }}"><x-icone nom="bulle" />Signaler une école</a>
            </div>
        @endif
    </section>
</x-layouts.public>
