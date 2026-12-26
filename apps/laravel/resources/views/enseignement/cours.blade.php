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
                    <form method="post" class="appel" action="{{ route('enseignement.appel',[$cours,$inscription]) }}">
                        @csrf
                        <input type="hidden" name="jour" value="{{ $jour }}">
                        <button name="present" value="1">Présent</button>
                        <button class="secondaire" name="present" value="0">Absent</button>
                    </form>
                @endif
            @endif
            @include('enseignement.resultat',['resultat'=>$resultats->get($inscription->id)])
            <p class="indication">Repère du groupe · {{ substr($inscription->id,-8) }}</p>
        </article>
    @empty
        <x-ui.vide>Aucune inscription à traiter aujourd’hui.</x-ui.vide>
    @endforelse
    {{ $liste->links() }}
    <p class="indication">Vous voyez seulement les élèves de ce groupe pour lesquels vous pouvez agir.</p>
    <h2>Ce cours</h2>
    @include('enseignement.detail')
    <x-essai-scolaire/>
    <x-changer-ecole :ecole="$cours->groupe->campus->institution"/>
</x-mise-en-page>
