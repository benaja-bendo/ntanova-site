@php
    $racine ??= '';
    $versEspaceEcole = \Illuminate\Support\Facades\Route::has('ecole.entree')
        ? route('ecole.entree')
        : (\Illuminate\Support\Facades\Route::has('mon-compte') ? route('mon-compte') : $racine.'/mon-compte');
    $versCompte = \Illuminate\Support\Facades\Route::has('mon-compte') ? route('mon-compte') : $racine.'/mon-compte';
    $versRepresentation = $racine !== ''
        ? $racine.'/representation'
        : (\Illuminate\Support\Facades\Route::has('representation.index') ? route('representation.index') : '/representation');
@endphp
<footer class="pied-accueil">
    <div class="cadre">
        <div class="pied-haut">
            <div class="signature">
                <a href="{{ $racine }}/" class="marque"><x-public.marque/>NTanova</a>
                <p>Annuaire des écoles et formations</p>
                <strong>République du Congo</strong>
            </div>
            <div class="pied-pro" aria-labelledby="pied-pro-titre">
                <h2 id="pied-pro-titre">Votre école sur NTanova</h2>
                <p>Retrouvez les services de votre école selon votre rôle.</p>
                <div class="pied-pro-actions">
                    <a class="pied-pro-cta" href="{{ $versEspaceEcole }}">Ouvrir l’espace écoles <x-public.icone nom="fleche"/></a>
                    <a class="pied-pro-lien" href="{{ $racine }}/pour-les-ecoles/">Pour les écoles</a>
                </div>
            </div>
        </div>

        <div class="pied-colonnes">
            <nav aria-label="Grand public">
                <h2>Grand public</h2>
                <a href="{{ $racine }}/ecoles/">Écoles et formations</a>
                <a href="{{ $racine }}/ecoles/?vue=carte">Carte des écoles</a>
                <a href="{{ $racine }}/villes/">Villes et quartiers</a>
                <a href="{{ $racine }}/orienter/">S’orienter</a>
                <a href="{{ $versCompte }}">Mon compte</a>
            </nav>
            <nav aria-label="Établissements">
                <h2>Établissements</h2>
                <a href="{{ $racine }}/pour-les-ecoles/">Pour les écoles</a>
                <a href="{{ $versEspaceEcole }}">Ouvrir l’espace écoles</a>
                <a href="{{ $versRepresentation }}">Représenter mon école</a>
                <a href="{{ $racine }}/demo/fiche-ecole/">Exemple de fiche</a>
            </nav>
            <nav aria-label="Fiabilité et terrain">
                <h2>Fiabilité &amp; terrain</h2>
                <a href="{{ $racine }}/methode/">Notre méthode</a>
                <a href="{{ $racine }}/donnees/">Données de l’annuaire</a>
                <a href="{{ $racine }}/contribuer/?type=manque&amp;depuis=pied">Signaler une école</a>
                <a href="{{ $racine }}/contribuer/?type=erreur&amp;depuis=pied">Corriger une fiche</a>
                <a href="{{ $racine }}/guide-relais/">Guide des relais</a>
            </nav>
            <nav aria-label="À propos de NTanova">
                <h2>NTanova</h2>
                <a href="{{ $racine }}/a-propos/">Qui sommes-nous&nbsp;?</a>
                <a href="{{ $racine }}/contact/?depuis=pied">Aide et contact</a>
                <a href="{{ $racine }}/contribuer/?depuis=pied">Contribuer</a>
                <a href="{{ $racine }}/contribuer/?type=retrait&amp;depuis=pied">Demander un retrait</a>
            </nav>
        </div>

        <div class="mentions">
            @if(App\Support\Demonstration::active())
                <span class="pied-demo">Démonstration · Données fictives</span>
            @else
                <span>NTanova · Congo-Brazzaville</span>
            @endif
            <nav aria-label="Mentions et confidentialité">
                <a href="{{ $racine }}/confidentialite/">Confidentialité</a>
                <a href="{{ $racine }}/mentions-legales/">Mentions et crédits</a>
            </nav>
        </div>
    </div>
</footer>
