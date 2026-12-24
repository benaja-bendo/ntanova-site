<x-mise-en-page :titre="$cours->subject" :ecole="$cours->groupe->campus->institution">
    <x-changer-ecole :ecole="$cours->groupe->campus->institution"/>
    <x-essai-scolaire/>
    <p>Professeur · {{ $cours->groupe->campus->institution->name }} · {{ $cours->groupe->campus->displayName() }}</p>
    @include('enseignement.detail')
    <h2>Mon groupe</h2>
    <p>Seules les inscriptions sur lesquelles vous pouvez intervenir apparaissent ici.</p>
    @forelse ($liste as $inscription)
        <article class="dossier" id="eleve-{{ $inscription->id }}">
            <h3>{{ $inscription->dossier->alias }}</h3>
            @if (session('eleve')===$inscription->id)
                <x-ui.message ton="succes" role="status" tabindex="-1" autofocus>{{ session('sur_place') }}</x-ui.message>
            @endif
            <p>Repère du groupe · {{ substr($inscription->id,-8) }}</p>
            @if ($cours->permet('appel'))
                <p>Appel du {{ now('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}</p>
                @if ($appel=$appels->get($inscription->id))
                    <p>{{ $appel->present ? 'Présence enregistrée' : 'Absence enregistrée' }}</p>
                @else
                    <form method="post" action="{{ route('enseignement.appel',[$cours,$inscription]) }}">
                        @csrf
                        <input type="hidden" name="jour" value="{{ $jour }}">
                        <button name="present" value="1">Présent</button>
                        <button class="secondaire" name="present" value="0">Absent</button>
                    </form>
                @endif
            @endif
            @include('enseignement.resultat',['resultat'=>$resultats->get($inscription->id)])
        </article>
    @empty
        <x-ui.vide>Aucune inscription à traiter aujourd’hui.</x-ui.vide>
    @endforelse
    {{ $liste->links() }}
    <p><a href="{{ route('enseignement.index') }}">Mes affectations de professeur</a></p>
</x-mise-en-page>
