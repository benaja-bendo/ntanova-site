<x-public.page titre="Mentions légales" description="Consultez les informations sur l’éditeur de NTanova, l’hébergement, les crédits de la carte, des illustrations et des polices, ainsi que les conditions de réutilisation."
    vitrine :assets="['resources/css/editorial.css']">
    <article class="ed-page cadre ed-article">
        <header class="ed-entree">
            <div>
                <p class="ed-kicker">Transparence</p>
                <h1>Mentions légales</h1>
                <p>NTanova recense des écoles et des formations en République du Congo, aussi appelée Congo-Brazzaville.</p>
            </div>
        </header>
        <section class="ed-section" id="editeur">
            <h2>Éditeur du site</h2>
            <p>NTanova est un projet porté par une personne, sans société immatriculée à ce jour. Son adresse est communiquée sur demande.</p>
            @if(config('contributions.responsable'))
                <p>{{ config('contributions.responsable') }} est responsable de la publication.</p>
            @endif
            @if(config('contributions.courriel'))
                <p>Adresse de contact <a href="mailto:{{ config('contributions.courriel') }}">{{ config('contributions.courriel') }}</a>.</p>
            @endif
            <a class="lien-icone" href="{{ route('contact') }}/">Écrire à NTanova</a>
        </section>
        <section class="ed-section" id="hebergement">
            <h2>Hébergement</h2>
            @if(config('contributions.hebergement'))
                <p>{{ config('contributions.hebergement') }}</p>
            @elseif(app()->isLocal() || config('espaces.simulation'))
                <p>Cette démonstration de NTanova fonctionne localement sur des données fictives.</p>
            @else
                <p><a href="{{ route('contact') }}/?sujet=site">Contacter l’éditeur pour connaître l’hébergeur</a>.</p>
            @endif
            @if(config('contributions.stockage'))
                <p>{{ config('contributions.stockage') }}</p>
            @endif
            <p>Infomaniak Network SA gère le domaine ntanova.com et le courrier. Son adresse est rue Eugène-Marziano 25, 1227 Les Acacias, Genève, Suisse.</p>
        </section>
        <section class="ed-section" id="creditsetlicences">
            <h2>Crédits et licences</h2>
            <dl class="ed-regles">
                <dt>Limites géographiques et fond de carte</dt>
                <dd>© Les contributeurs d’<a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>, données sous licence <a href="https://opendatacommons.org/licenses/odbl/1-0/">ODbL 1.0</a>. Le fond allégé par NTanova provient d’un extrait de Protomaps. La bibliothèque MapLibre GL JS est sous licence BSD.</dd>
                <dt>Polices</dt>
                <dd>Source Serif 4 et Nunito Sans sont servies par ce site. Les ressources de la marque utilisent aussi Noto Sans et Poppins, sous licence SIL Open Font License.</dd>
                <dt>Dessins et icônes</dt>
                <dd>Illustrations de NTanova avec des objets de Phosphor Icons (licence MIT), icônes de Lucide (licence ISC) et de Tabler Icons (licence MIT).</dd>
                <dt>Fiches, sources et dates</dt>
                <dd>Pour certains établissements de l’enseignement général, la source initiale est l’<a href="https://annuaire.meppsa.cg/" rel="noreferrer">annuaire e-MEPPSA du ministère</a>. NTanova édite ses fiches de façon indépendante.</dd>
                <dd>Les données de NTanova relèvent des <a href="{{ route('donnees') }}/#conditions">conditions de réutilisation de l’annuaire</a>.</dd>
            </dl>
        </section>
        <section class="ed-section" id="signaler">
            <h2>Signaler un contenu</h2>
            <p><a href="{{ route('contribuer') }}/?type=erreur">Signalez une erreur</a> ou <a href="{{ route('contribuer') }}/?type=retrait">demandez un retrait</a>. Consultez également <a href="{{ route('confidentialite') }}/#droits">vos droits</a> et <a href="{{ route('methode') }}/">notre méthode</a>.</p>
        </section>
    </article>
</x-public.page>
