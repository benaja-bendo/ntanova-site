@use(App\Support\AdressesPubliques)

<x-public.page titre="Contacter NTanova au Congo-Brazzaville"
    description="Écrivez à NTanova au sujet d’une fiche, d’une formation, de votre établissement ou des données de l’annuaire."
    vitrine :assets="['resources/css/editorial.css', 'resources/js/contributions.js']"
    :canonique="AdressesPubliques::absolue('contact/')" :indexable="! $erreurs && ! $fiche && ! $motif">
    <div class="ed-page cadre">
        <header class="ed-entree">
            <div>
                <p class="ed-kicker">Contacter l’équipe de NTanova</p>
                <h1>{{ $motif[0] ?? 'Écrire à NTanova' }}</h1>
                <p>{{ $motif[1] ?? 'Vous avez une question sur une formation, une fiche ou le fonctionnement du site ? Écrivez-nous sans créer de compte.' }}</p>
            </div>
            <img src="/dessins/repere-echanger.svg" alt="" width="270" height="180">
        </header>
        <div class="ed-colonnes">
            <div>
                @include('editorial.disposition')
            </div>
            <aside aria-label="Autres démarches">
                <section class="panneau">
                    <h2>Une fiche à corriger&nbsp;?</h2>
                    <p>Pour signaler une école absente, une erreur ou une information à retirer, utilisez la démarche correspondante.</p>
                    <a class="lien-icone" href="{{ route('contribuer') }}/?depuis=contact{{ $fiche ? '&ecole='.$fiche['numero'] : '' }}">Contribuer à l’annuaire</a>
                </section>
                @include('editorial.canaux')
            </aside>
        </div>
    </div>
</x-public.page>
