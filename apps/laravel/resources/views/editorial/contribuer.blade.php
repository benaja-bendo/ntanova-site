@use(App\Actions\Messages\Formulaire)
@use(App\Support\AdressesPubliques)
<x-public.page titre="Proposer une école, corriger une fiche ou demander un retrait"
    description="Signalez à NTanova une école absente au Congo-Brazzaville, une erreur sur une fiche ou une information à retirer. Ces démarches se font sans compte."
    vitrine :assets="['resources/css/editorial.css', 'resources/js/contributions.js']"
    :canonique="AdressesPubliques::absolue('contribuer/')" :indexable="$ouvertes && ! $erreurs && ! $fiche">
    <div class="ed-page cadre">
        <header class="ed-entree">
            <div>
                <p class="ed-kicker">Contribuer à l’annuaire · Sans compte</p>
                <h1>{{ Formulaire::NATURES[$nature] ?? 'Que souhaitez-vous signaler ?' }}</h1>
                <p>{{ match($nature) {
                    'absente' => 'Indiquez le nom et la localité. Vous pouvez signaler une école ou un centre partout en République du Congo.',
                    'erreur' => 'Dites ce qui a changé et ce qui devrait apparaître. NTanova examine votre demande avant de modifier la fiche.',
                    'retrait' => 'Désignez l’information concernée sans la recopier. NTanova vous recontacte pour vérifier la demande.',
                    default => 'Choisissez votre démarche. Votre message est adressé à NTanova et reste privé.',
                } }}</p>
            </div>
            <img src="/dessins/repere-fiche.svg" alt="" width="270" height="180">
        </header>
        @if($nature)
            <div class="ed-colonnes">
                <div>
                    @include('editorial.disposition')
                </div>
                <aside aria-label="Autres démarches">
                    <section class="panneau">
                        <h2>Changer de démarche</h2>
                        <a class="lien-icone" href="{{ route('contribuer') }}/{{ $fiche ? '?ecole='.$fiche['numero'] : '' }}">Voir les trois démarches</a>
                        <p>Pour une autre question, <a href="{{ route('contact') }}/">écrivez à NTanova</a>.</p>
                    </section>
                    @include('editorial.canaux')
                </aside>
            </div>
        @else
            @if($fiche)
                <p class="ed-kicker">{{ $fiche['nom'] }} · nº {{ $fiche['numero'] }}</p>
            @endif
            <div class="ed-cartes">
                @foreach(Formulaire::TYPES as $type => $demarche)
                    <article class="panneau ed-choix">
                        <h2><a href="{{ route('contribuer') }}/?type={{ $type }}&amp;depuis={{ $valeurs['origine'] }}{{ $type !== 'manque' && $fiche ? '&ecole='.$fiche['numero'] : '' }}">{{ Formulaire::NATURES[$demarche] }}</a></h2>
                        <p>{{ match($type) {
                            'manque' => 'Vous connaissez un établissement absent de la liste ? Son nom et sa localité nous aident à le retrouver.',
                            'erreur' => 'Une adresse, des niveaux ou des horaires ont changé ? Précisez le renseignement à revoir.',
                            'retrait' => 'Un numéro, une photo ou une information vous concerne ? Indiquez la fiche à examiner.',
                        } }}</p>
                    </article>
                @endforeach
            </div>
            <div class="ed-section">
                <p>Les propositions sont relues avant toute publication. <a href="{{ route('methode') }}/">Comment NTanova vérifie les informations</a>.</p>
                <a class="lien-icone" href="{{ route('contact') }}/">Poser une autre question à NTanova</a>
                @unless($ouvertes)
                    @include('editorial.canaux')
                @endunless
            </div>
        @endif
    </div>
</x-public.page>
