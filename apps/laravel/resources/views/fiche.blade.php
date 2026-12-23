@use('App\Support\Enseignement')
@use('App\Support\AdressesPubliques')
@use('App\Support\TelephoneCongo')
@use('App\Actions\Pages\PresenterSite')
@use('Illuminate\Support\Arr')
@php($cheminContact = '/contact/fiche/'.$numero.'/?'.Arr::query(['depuis' => 'fiche', 'sujet' => 'donnees', ...$choixPublic]))
<x-public.page :titre="$titre" :description="$description" rubrique="ecoles" :canonique="$canonique"
    :image="$couverture ? AdressesPubliques::absolue(route('partage.photo', [$numero, $couverture->public_code], false)) : AdressesPubliques::absolue('partage/ecoles/'.$site->public_slug.'-'.$numero.'.png')" :donnees="$donnees"  :assets="['resources/css/fiche.css', 'resources/js/partage.js']">
    <article class="cadre fiche" data-fiche="{{ $numero }}" data-version-page="{{ $site->page_version }}">
        <nav class="chemin" aria-label="Fil d’Ariane">
            <a href="/ecoles/" data-retour>Écoles</a>
            @if($site->city)<a href="/ecoles/{{ Str::slug($site->city) }}/">{{ $site->city }}</a>@endif
            @if($site->district && $site->district !== $site->city)<a href="{{ AdressesPubliques::annuaire(['ville' => $site->city, 'ou' => $site->district]) }}">{{ $site->district }}</a>@endif
        </nav>
        <header @class(['fiche-entete','illustree'=>$couverture && !$detail])>
            <div>
                <div class="identite">
                    <x-public.identite :site="$site" :logo="$logo" :cycles="array_keys($cycles)"/>
                    <div>
                        <h1>{{ $nom }}</h1>
                        @if($site->label && $site->label !== $nom)<strong>{{ $site->label }}</strong>@endif
                        @if($resume && !$detail)<p class="resume">{{ $resume }}</p>@endif
                        <p class="doux">{{ implode(' · ',array_filter([$lieu,$type])) }}</p>
                        <div class="preuves">
                            @if($site->surveyed_at)<span>Vu sur place le {{ Enseignement::date($site->surveyed_at) }}</span>@endif
                            @if($site->origin==='school')<span>Déclaré par l’établissement</span>@endif
                            @if($confirmation)<span>Page confirmée par la direction le {{ $confirmation }}.</span>@endif
                            @if(!$site->surveyed_at && $site->origin!=='school' && !$confirmation)<span>Ajouté par NTanova, sans visite sur place</span>@endif
                        </div>
                    </div>
                </div>
                @if($indisponible)
                    <p class="alerte" role="status"><strong>Ce choix n’est plus disponible à cette adresse.</strong> Vous pouvez consulter les informations actuelles de l’établissement.</p>
                @endif
                @if($position && !$terrain)
                    <p class="alerte"><strong>Entrée à confirmer.</strong> Cette position n’a pas été vérifiée sur place par NTanova. {{ $telephone ? 'Appelez avant de vous déplacer.' : ($site->landmark ? 'Vérifiez le repère avant de vous déplacer.' : 'Renseignez-vous avant de vous déplacer.') }}</p>
                @endif
                @if($telephone)
                    <div class="telephone">
                        <a class="bouton" href="tel:{{ $telephone }}" data-mesure-contact><x-public.icone nom="telephone"/>{{ PresenterSite::ACTIONS['telephone'] }}</a>
                        <div>
                            @if(isset($rubriques['telephone']))
                                <x-public.accord section="telephone" :numero="$numero" :rubrique="$rubriques['telephone']"/>
                            @else
                                <strong>{{ TelephoneCongo::lisible($telephone) }}</strong>
                            @endif
                            <p class="note">{{ $sourceTelephone }}</p>
                        </div>
                    </div>
                @endif
                @if($sansContact)
                    <p>{{ PresenterSite::SANS_CONTACT }}</p>
                @endif
                <div class="actions">
                    @if($joignable)
                        <a @class(['bouton', 'secondaire' => $premiereAction !== 'question']) href="{{ route('dialogue.ecrire', [$numero, ...$choixPublic, ...($choixPublic ? ['sujet' => isset($choixPublic['classe']) ? 'inscription' : 'formation'] : [])]) }}" data-mesure-contact>{{ PresenterSite::ACTIONS['question'] }}</a>
                    @endif
                    @if($whatsapp)<a class="bouton secondaire" rel="noreferrer" href="{{ $whatsapp }}" data-mesure-contact>WhatsApp</a>@endif
                    @if($siteWeb)<a @class(['bouton', 'secondaire' => $premiereAction !== 'site_web']) href="{{ $siteWeb }}" rel="noreferrer" data-mesure-contact>{{ PresenterSite::ACTIONS['site_web'] }}</a>@endif
                    @if($site->landmark)
                        <a @class(['bouton', 'secondaire' => $premiereAction !== 'repere']) href="#lieu"><x-public.icone nom="lieu"/>{{ PresenterSite::ACTIONS['repere'] }}</a>
                    @elseif($position)
                        <a @class(['bouton', 'secondaire' => $premiereAction !== 'carte']) href="{{ route('annuaire') }}/?vue=carte&amp;ecole={{ $numero }}"><x-public.icone nom="carte"/>{{ PresenterSite::ACTIONS['carte'] }}</a>
                    @endif
                    @if($sansContact)<a @class(['bouton', 'secondaire' => $premiereAction !== 'prevenir']) href="{{ $cheminContact }}">{{ PresenterSite::ACTIONS['prevenir'] }}</a>@endif
                    @if($facebook)<a class="bouton secondaire" href="{{ $facebook }}" rel="noreferrer" data-mesure-contact>Facebook</a>@endif
                    <details class="partage">
                        <summary class="bouton secondaire" aria-label="Partager la page"><x-public.icone nom="partager"/>Partager</summary>
                        <div class="panneau">
                            <label for="lien-partage">{{ $selection ? 'Lien vers votre sélection' : 'Lien court, accessible sans compte' }}</label>
                            <input id="lien-partage" readonly value="{{ $court }}">
                            <div class="actions">
                                <button type="button" class="bouton" data-copier="lien-partage" hidden>Copier le lien</button>
                                <button type="button" class="bouton secondaire" data-partager hidden>Partager le lien</button>
                            </div>
                            <p class="note" role="status"></p>
                        </div>
                    </details>
                </div>
                @if(!$indisponible && ($detail || $classe))
                    <div class="choix-recu">
                        <p class="etiquette">Votre sélection sur ce site</p>
                        @if($detail)
                            @include('fiche.formation', ['formation' => $detail, 'selectionnee' => true])
                        @else
                            <h2>{{ $classe }}</h2>
                            @if(isset($classes[$choix['classe']]))
                                @foreach($frais->where('level_label',$classe) as $tarif)
                                    @if(Str::startsWith($choix['classe'],$tarif->cycle.'-') && !isset($rubriques['frais']))
                                        <p>{{ $tarif->texte() }}</p>
                                        <p class="note">Publication autorisée le {{ Enseignement::date($tarif->confirmed_on) }}.</p>
                                    @endif
                                @endforeach
                            @endif
                            @if(isset($classes[$choix['classe']]))
                                <p>Confirmez auprès de l’établissement que cette classe est ouverte cette année ainsi que les conditions d’inscription.</p>
                            @else
                                <p>Demandez à l’établissement les classes ouvertes et les conditions d’entrée.</p>
                            @endif
                        @endif
                        <a class="lien-icone" href="{{ $cheminPage }}">Voir toute la page</a>
                    </div>
                @endif
                @if($classe && isset($classes[$choix['classe'] ?? '']) && isset($rubriques['frais']))
                    <a class="lien-icone" href="#frais">Consulter les frais par classe</a>
                @endif
            </div>
            @if($couverture && !$detail)
                <a @class(['photo-couverture', 'en-hauteur' => $couverture->height > $couverture->width]) href="{{ route('annuaire.media', [$numero, $couverture->public_code, 'grand']) }}" data-photo>
                    <img alt="{{ $couverture->alt_text ?: ($couverture->kind==='signboard'?'Enseigne de ':'Photo de ').$nom }}" width="{{ $couverture->width }}" height="{{ $couverture->height }}" fetchpriority="high"
                        src="{{ route('annuaire.media', [$numero, $couverture->public_code, 'apercu']) }}">
                    @if($legendeCouverture)<span>{{ $legendeCouverture }}</span>@endif
                </a>
            @endif
        </header>
        @php($avecFrais = isset($rubriques['frais']) || $frais->isNotEmpty())
        <nav class="sections" aria-label="Sections de la page">
            <a href="#cours">{{ $formations->isNotEmpty() ? 'Les formations' : 'Les niveaux' }}</a>
            @if($avecFrais)<a href="#frais">Les frais</a>@endif
            @if($inscriptions->isNotEmpty() || $echeance)<a href="#inscriptions">Inscriptions</a>@endif
            @if($capacites)<a href="#classes">Classes</a>@endif
            <a href="#lieu">Où le trouver</a>
            @if($galerie->isNotEmpty())<a href="#photos">Photos</a>@endif
            @if($autres->isNotEmpty())<a href="#sites">Autres sites</a>@endif
        </nav>
        <div class="fiche-corps">
            <div class="fiche-contenu">
                @include('fiche.cours')
                @include('fiche.renseignements')
                @include('fiche.complements')
            </div>
            @include('fiche.lieu')
        </div>
        <footer class="fiche-suite">
            <div>
                <h2>Une information vous manque ?</h2>
                <a href="{{ $cheminContact }}">Demander une précision à NTanova</a>
                <a href="/contribuer/?type=erreur&amp;ecole={{ $numero }}&amp;depuis=fiche">Signaler une erreur à NTanova</a>
            </div>
            <div>
                <h2>Vous dirigez cet établissement ?</h2>
                <p>Proposez une correction. L’équipe de NTanova la relit avant publication.</p>
                <a href="{{ route('representation.index', ['numero'=>$numero]) }}">Je représente cette école</a>
                <a href="{{ config('espaces.hotes') ? route('ecole.entree') : route('mon-compte') }}">Accéder à mon école</a>
                @if(App\Support\ServicesScolaires::actif())
                    <a href="{{ route('scolarite.demandes', ['numero'=>$numero]) }}">Rejoindre cette école</a>
                @endif
            </div>
        </footer>
        <p class="note">Page nº {{ $numero }}@if($site->updated_at) · Mise à jour le {{ Enseignement::date($site->updated_at) }}@endif</p>
    </article>
    <dialog class="visionneuse" aria-label="Photo de l’établissement">
        <form method="dialog"><button class="bouton">Fermer <x-public.icone nom="fermer"/></button></form>
        <img alt="">
    </dialog>
</x-public.page>
