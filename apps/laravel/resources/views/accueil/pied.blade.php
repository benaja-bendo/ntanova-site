@php($racine ??= '')
<footer class="pied-accueil">
    <div class="cadre">
        <div class="signature">
            <a href="{{ $racine }}/" class="marque"><x-public.marque/>NTanova</a>
            <p>Rapprocher les écoles de celles et ceux qui veulent apprendre.</p>
            <strong>République du Congo</strong>
        </div>
        <nav aria-label="Explorer">
            <h2>Explorer</h2>
            <a href="{{ $racine }}/ecoles/">Écoles et formations</a>
            <a href="{{ $racine }}/villes/">Villes et quartiers</a>
            <a href="{{ $racine }}/ecoles/?vue=carte">Carte des écoles</a>
            <a href="{{ $racine }}/orienter/">S’orienter</a>
        </nav>
        <nav aria-label="Participer">
            <h2>Participer</h2>
            <a href="{{ $racine }}/pour-les-ecoles/">Pour les écoles</a>
            <a href="{{ $racine }}/contribuer/?type=manque&amp;depuis=pied">Signaler une école</a>
            <a href="{{ $racine }}/contribuer/?depuis=pied">Contribuer</a>
            <a href="{{ $racine }}/guide-relais/">Guide des relais</a>
            <a href="{{ $racine }}/donnees/">Données</a>
        </nav>
        <nav aria-label="NTanova">
            <h2>NTanova</h2>
            <a href="{{ $racine }}/a-propos/">Qui sommes-nous ?</a>
            <a href="{{ $racine }}/methode/">Notre méthode</a>
            <a href="{{ route('mon-compte') }}">Mon compte</a>
            <a href="{{ $racine }}/contact/?depuis=pied">Aide et contact</a>
            <a href="{{ $racine }}/contribuer/?type=erreur&amp;depuis=pied">Corriger une fiche</a>
            <a href="{{ $racine }}/contribuer/?type=retrait&amp;depuis=pied">Demander un retrait</a>
        </nav>
        <div class="mentions">
            @if(App\Support\Demonstration::active())<span>Démonstration · Données fictives</span>@endif
            <a href="{{ $racine }}/confidentialite/">Confidentialité</a>
            <a href="{{ $racine }}/mentions-legales/">Mentions et crédits</a>
        </div>
    </div>
</footer>
