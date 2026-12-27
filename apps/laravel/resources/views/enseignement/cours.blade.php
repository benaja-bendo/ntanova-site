@use('App\Actions\Scolarite\CadreDuCours')
<x-mise-en-page :titre="$cours->subject" :ecole="$cours->groupe->campus->institution">
    <p>Professeur · {{ $cours->groupe->libelle() }} · {{ $cours->groupe->campus->institution->name }} · {{ $cours->groupe->campus->nomEtVille() }}</p>
    <h2>{{ $cours->permet('appel') ? 'Appel du '.now('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') : 'Mon groupe' }}</h2>
    @forelse ($liste as $inscription)
        <article class="dossier eleve-cours" id="eleve-{{ $inscription->id }}">
            <h3>{{ $inscription->dossier->alias }}</h3>
            @if (session('eleve')===$inscription->id)
                <x-ui.message ton="succes" role="status" tabindex="-1" autofocus>{{ session('sur_place') }}</x-ui.message>
            @endif
            @if ($cours->permet('appel'))
                @if ($appel=$appels->get($inscription->id))
                    <p>{{ $appel->present ? 'Présence enregistrée' : 'Absence enregistrée' }}</p>
                @else
                    {{-- Rien n'est choisi d'avance. L'autre choix corrige, tant que l'appel n'est pas enregistré. --}}
                    <div class="appel" role="radiogroup" aria-label="{{ $inscription->dossier->alias }}">
                        @foreach (['1' => 'Présent', '0' => 'Absent'] as $valeur => $mot)
                            <label><input type="radio" form="appel" name="presents[{{ $inscription->id }}]" value="{{ $valeur }}" @checked(old('presents.'.$inscription->id) === (string) $valeur)> {{ $mot }}</label>
                        @endforeach
                    </div>
                @endif
            @endif
            @include('enseignement.resultat',['resultat'=>$resultats->get($inscription->id)])
        </article>
    @empty
        <x-ui.vide>Aucune inscription à traiter aujourd’hui.</x-ui.vide>
    @endforelse
    @if ($cours->permet('appel') && $liste->contains(fn ($inscription) => ! $appels->has($inscription->id)))
        <form method="post" id="appel" data-appel="{{ $cours->id }}" action="{{ route('enseignement.appel', $cours) }}">
            @csrf
            <input type="hidden" name="jour" value="{{ $jour }}">
            <x-erreur champ="presents" viser/>
            <x-erreur champ="jour" viser/>
            <x-erreur champ="liste" viser/>
            {{-- Ceux d'une autre page, dans un très grand groupe, restent aussi à pointer. --}}
            @php($ici = $liste->filter(fn ($inscription) => ! $appels->has($inscription->id))->count())
            <p role="status"><strong data-restent="{{ $restent - $ici }}">{{ CadreDuCours::direRestent($restent) }}</strong></p>
            <p>Relisez vos choix. Une fois enregistré, un appel ne se change plus.</p>
            <button>Enregistrer l’appel</button>
        </form>
    @endif
    @if ($liste->hasPages())
        <p>Ce groupe compte {{ $liste->total() }} élèves : la liste en montre {{ $liste->perPage() }} à la fois. Enregistrez l’appel avant de changer de page.</p>
        {{ $liste->links() }}
    @endif
    <p class="indication">Vous voyez seulement les élèves de ce groupe pour lesquels vous pouvez agir.</p>
    <h2>Ce cours</h2>
    @include('enseignement.detail')
    <x-essai-scolaire/>
    <x-changer-ecole :ecole="$cours->groupe->campus->institution"/>
</x-mise-en-page>
