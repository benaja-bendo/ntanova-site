<footer class="pied-accueil">
    <div class="cadre">
        <div class="signature">
            <a href="/" class="marque"><x-public.marque/>NTanova</a>
            <p>Rapprocher les écoles de celles et ceux qui veulent apprendre.</p>
            <strong>République du Congo</strong>
        </div>
        <nav aria-label="Explorer">
            <h2>Explorer</h2>
            <a href="/ecoles/">Écoles et formations</a>
            <a href="/villes/">Villes et quartiers</a>
            <a href="/ecoles/?vue=carte">Carte des écoles</a>
            <a href="/orienter/">S’orienter</a>
        </nav>
        <nav aria-label="Participer">
            <h2>Participer</h2>
            <a href="/pour-les-ecoles/">Pour les écoles</a>
            <a href="/contribuer/?type=manque">Signaler une école</a>
            <a href="/contribuer/">Contribuer</a>
            <a href="/guide-relais/">Guide des relais</a>
            <a href="/donnees/">Données</a>
        </nav>
        <nav aria-label="NTanova">
            <h2>NTanova</h2>
            <a href="/a-propos/">Qui sommes-nous ?</a>
            <a href="{{ route('mon-compte') }}">Mon compte</a>
            <a href="/contact/">Aide et contact</a>
            <a href="/contribuer/?type=erreur">Corriger une fiche</a>
            <a href="/contribuer/?type=retrait">Demander un retrait</a>
        </nav>
        <div class="mentions">
            @unless(App\Support\AdressesPubliques::indexable())<span>Démonstration · Données fictives</span>@endunless
            <a href="/confidentialite/">Confidentialité</a>
            <a href="/mentions-legales/">Mentions et crédits</a>
        </div>
    </div>
</footer>
