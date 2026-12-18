{{--
    Mentions légales (src/pages/mentions-legales.astro, ticket 149, décision du fondateur du 08/11/2026) : qui édite le site, qui
    l'héberge, à qui appartiennent les données et les fonds de carte. Texte repris mot pour mot ; le nom du responsable et
    l'adresse de contact viennent de la configuration. Hébergeurs et crédits relus le 25/11/2026 (recette du lot 6) : ce sont
    ceux du site en ligne, à revoir le jour où l'hébergement de Laravel sera décidé.
--}}
@use('App\Routing\PagesAstro')
@php
    $responsable = config()->string('ntanova.responsable');
    $courriel = config()->string('ntanova.contact_email');
@endphp
<x-page-de-texte
    titre="Mentions légales · NTanova"
    description="Qui édite ntanova.com, qui l’héberge, et à qui appartiennent les données, les fonds de carte et les polices."
    surtitre="Transparence"
    intitule="Mentions légales"
>
    <x-slot:chapeau>
        <p class="texte-doux">ntanova.com recense les écoles de la République du Congo (Congo-Brazzaville). Cette page dit qui édite le site et l’héberge, et les droits de chacun sur ce qu’il montre.</p>
    </x-slot:chapeau>

    <section class="carte bloc" id="editeur">
        <h2>Éditeur du site</h2>
        <p><strong>NTanova</strong></p>
        <ul>
            <li>Responsable de la publication&nbsp;: @if ($responsable !== ''){{ $responsable }}@else<span class="a-completer">[nom du responsable]</span>@endif</li>
            <li>Contact&nbsp;: @if ($courriel !== '')<a href="mailto:{{ $courriel }}">{{ $courriel }}</a>@else<span class="a-completer">[adresse électronique]</span>@endif</li>
            <li>NTanova est un projet porté par une personne, sans société immatriculée à ce jour.</li>
            <li>Adresse&nbsp;: communiquée sur demande.</li>
        </ul>
        <x-contact-ntanova :formulaire="['vers' => 'contact', 'depuis' => 'direct', 'texte' => 'Écrire à NTanova']" />
    </section>

    <section class="carte bloc" id="hebergement">
        <h2>Hébergement</h2>
        <ul>
            <li><strong>Site et fond de carte</strong>&nbsp;: Cloudflare, Inc., 101 Townsend St, San Francisco, CA 94107, États-Unis.</li>
            <li><strong>Base de données et photos</strong>&nbsp;: Supabase Pte. Ltd., 65 Chulia Street #38-02/03, OCBC Centre, Singapour 049513&nbsp;; données gardées en région Paris (France).</li>
            <li><strong>Nom de domaine ntanova.com et courrier</strong>&nbsp;: Infomaniak Network SA, rue Eugène-Marziano 25, 1227 Les Acacias (Genève), Suisse.</li>
        </ul>
    </section>

    <section class="carte bloc large" id="creditsetlicences">
        <h2>Crédits et licences</h2>
        <ul>
            <li><strong>Limites de quartiers, d’arrondissements et de villes, fond de carte</strong>&nbsp;: © les contributeurs d’<a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>, données sous licence ODbL. Le fond de carte est tiré de l’extrait de Protomaps, allégé par NTanova.</li>
            <li><strong>Bibliothèque de carte</strong>&nbsp;: MapLibre GL JS (licence BSD).</li>
            <li><strong>Polices</strong>&nbsp;: Source Serif 4, Nunito Sans et Noto Sans (Poppins dans les images de partage et le guide du relais), sous licence SIL Open Font License, servies par ce site.</li>
            <li><strong>Dessins et icônes</strong>&nbsp;: dessins de NTanova, avec des objets de Phosphor Icons (licence MIT)&nbsp;; certaines icônes viennent de Lucide (licence ISC) et de Tabler Icons (licence MIT).</li>
            <li><strong>Fiches, preuves, dates</strong>&nbsp;: données de NTanova. Les conditions de réutilisation sont sur la page <a href="{{ PagesAstro::CONDITIONS }}">Données de l’annuaire</a>.</li>
        </ul>
    </section>

    <section class="carte bloc large" id="signaler">
        <h2>Signaler un contenu</h2>
        <p>Une fiche erronée, un contenu à retirer, un numéro à effacer&nbsp;: écrivez-nous, comme expliqué sur la page <a href="{{ PagesAstro::CONFIDENTIALITE }}">Confidentialité</a>. Comment les fiches sont tenues&nbsp;: <a href="{{ PagesAstro::METHODE }}">Fiabilité des informations</a>.</p>
    </section>
</x-page-de-texte>
