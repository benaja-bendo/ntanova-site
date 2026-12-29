<x-mise-en-page :titre="$ecoles->isEmpty() ? 'Espace écoles' : 'Choisir un établissement'">
    <p class="identite-personne">Connecté en tant que <strong>{{ auth()->user()->name }}</strong></p>

    @if ($ecoles->isNotEmpty())
        @if ($ecoles->count() > 1)
            <p class="indication">Vous avez accès à {{ $ecoles->count() }} écoles.</p>
        @endif
        <div class="places">
            @foreach($ecoles as $ecole)
                <a class="choix choix-ecole" href="{{ route('ecole.choisir',$ecole) }}">
                    <x-rond-ecole :ecole="$ecole"/>
                    <div>
                        <strong>{{ $ecole->name }}</strong>
                        @foreach($fonctions->get($ecole->id) as $fonction)
                            <span>{{ $fonction['nom'] }} · {{ $fonction['detail'] }}</span>
                        @endforeach
                        {{-- « Tout l’établissement » ne dit pas où : ses lieux publics le précisent. --}}
                        @if ($fonctions->get($ecole->id)->contains('detail', 'Tout l’établissement') && $ecole->campuses->isNotEmpty())
                            <span>{{ $ecole->campuses->map(fn ($site) => $site->nomEtVille($ecole->campuses))->implode(', ') }}</span>
                        @endif
                    </div>
                </a>
            @endforeach
        </div>
    @else
        <section class="dossier" aria-labelledby="titre-aucun-etab">
            <h2 id="titre-aucun-etab" class="mt-0">Aucun établissement rattaché à ce compte</h2>
            <div class="places">
                <x-ui.place :href="route('mon-compte').'#invitations'" nom="J’ai reçu une invitation" detail="Retrouver l’invitation dans mon compte" icone="message"/>
                <x-ui.place :href="route('representation.index')" nom="Représenter une école" detail="Pour la direction ou le promoteur" icone="ecole"/>
                @if(\App\Support\ServicesScolaires::actif())
                    <x-ui.place :href="route('scolarite.demandes')" nom="Rejoindre une école" detail="Retrouver mon inscription en tant qu’élève ou étudiant" icone="equipe"/>
                @endif
                @if (\App\Support\ServicesScolaires::actif('famille'))
                    <x-ui.place :href="route('famille.demandes')" nom="Suivre la scolarité de mon enfant" icone="livre"/>
                @endif
            </div>
            <p class="mb-0"><a class="lien-compte" href="{{ route('annuaire') }}/">Annuaire public →</a></p>
        </section>
    @endif
</x-mise-en-page>
