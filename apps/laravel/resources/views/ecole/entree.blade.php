<x-mise-en-page :titre="$ecoles->isEmpty() ? 'Espace écoles' : 'Choisir un établissement'">
    <p class="identite-personne">Connecté en tant que <strong>{{ auth()->user()->name }}</strong></p>

    @if ($ecoles->isNotEmpty())
        @if ($ecoles->count() > 1)
            <p class="indication">Vous avez accès à {{ $ecoles->count() }} écoles. Choisissez celle que vous souhaitez ouvrir.</p>
        @else
            <p class="indication">Sélectionnez l’établissement que vous souhaitez ouvrir.</p>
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
            <p class="indication">Pour gérer une école sur NTanova, acceptez une invitation de votre direction ou demandez l’accès officiel pour votre établissement.</p>
            <div class="places">
                <x-ui.place :href="route('mon-compte').'#invitations'" nom="J’ai reçu une invitation" detail="Consulter et accepter mes invitations en attente" icone="message"/>
                <x-ui.place :href="route('representation.index')" nom="Revendiquer mon établissement" detail="Demander un accès officiel de direction ou de promotion" icone="ecole"/>
                @if(\App\Support\ServicesScolaires::actif())
                    <x-ui.place :href="route('scolarite.demandes')" nom="Rejoindre une école" detail="Demander un rattachement scolaire" icone="equipe"/>
                @endif
            </div>
            <p class="mb-0"><a class="lien-compte" href="{{ route('annuaire') }}/">Consulter l’annuaire public →</a></p>
        </section>
    @endif
</x-mise-en-page>
