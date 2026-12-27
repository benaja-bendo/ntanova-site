@use('App\Actions\Pilotage\DemandesATraiter')
@use('App\Actions\Pilotage\MesuresDePilotage')
@use('App\Support\Enseignement')
{{-- Quatre nombres au plus. Chacun dit ce qu'il compte, sur combien, sur quels jours, et mène à la liste où agir. --}}
@php($depuis = Enseignement::date(MesuresDePilotage::debut()))
<section class="reperes" aria-labelledby="titre-reperes">
    <h2 id="titre-reperes">Où en est l’annuaire</h2>
    <ul>
        @if ($mesures)
            @php(['questions' => $questions, 'releves' => $releves] = $mesures)
            <li data-mesure="utiles">
                <h3>Pages utiles</h3>
                <p><a href="{{ route('admin.catalogue.index', ['liste' => 'utiles']) }}"><strong>{{ $mesures['utiles'] }}</strong> sur {{ Enseignement::nombre($mesures['en_ligne'], 'page en ligne', 'pages en ligne') }}</a></p>
                <p class="indication">Aujourd’hui, avec des horaires et un prix. Une école à deux adresses compte pour deux pages.</p>
                @if ($mesures['a_completer'])<p><a class="lien-compte" href="{{ route('admin.catalogue.index', ['liste' => 'a_completer']) }}">{{ $mesures['a_completer'] === 1 ? 'Compléter la page qui reste' : 'Compléter les '.$mesures['a_completer'].' autres' }}</a></p>@endif
            </li>
            <li data-mesure="questions">
                <h3>Questions des familles</h3>
                <p><strong>{{ $questions['repondues'] }}</strong> {{ $questions['repondues'] < 2 ? 'répondue' : 'répondues' }} sur {{ Enseignement::nombre($questions['recues'], 'reçue', 'reçues') }}</p>
                <p class="indication">Envoyées aux écoles depuis le {{ $depuis }}. Les 7 jours d’avant : {{ $questions['avant_recues'] ? $questions['avant_repondues'].' sur '.$questions['avant_recues'] : 'aucune' }}.</p>
                @if ($questions['ecoles'])<p><a class="lien-compte" href="{{ route('admin.catalogue.index', ['liste' => 'questions']) }}">{{ $questions['ecoles'] === 1 ? '1 école doit encore répondre' : $questions['ecoles'].' écoles doivent encore répondre' }}</a></p>@endif
            </li>
        @endif
        <li data-mesure="retard">
            <h3>Travail en retard</h3>
            <p>@if ($retard['nombre'])<a href="{{ route('admin', ['filtre' => DemandesATraiter::RETARD]) }}"><strong>{{ $retard['nombre'] }}</strong> sur {{ Enseignement::nombre($nombres['tout'], 'demande', 'demandes') }}</a>@else<strong>0</strong> sur {{ Enseignement::nombre($nombres['tout'], 'demande', 'demandes') }}@endif</p>
            <p class="indication">Attendent NTanova depuis plus de {{ DemandesATraiter::JOURS_DE_RETARD }} jours.@if ($retard['nombre']) {{ $retard['recentes'] ? Enseignement::nombre($retard['recentes'], 'devenue', 'devenues').' en retard cette semaine.' : 'Aucune n’est devenue en retard cette semaine.' }}@endif</p>
        </li>
        @if ($mesures)
            <li data-mesure="releves">
                <h3>Relevés acceptés</h3>
                <p>@if ($releves['acceptes'])<a href="{{ route('admin.signalements.index', ['liste' => 'acceptes']) }}"><strong>{{ $releves['acceptes'] }}</strong> {{ $releves['acceptes'] < 2 ? 'relevé de terrain' : 'relevés de terrain' }}</a>@else<strong>0</strong> relevé de terrain @endif</p>
                <p class="indication">Depuis le {{ $depuis }}@if ($releves['acceptes']) : {{ Enseignement::nombre($releves['nouveaux'], 'nouveau lieu', 'nouveaux lieux') }}, {{ Enseignement::nombre($releves['connus'], 'fiche déjà connue', 'fiches déjà connues') }}@endif. Les 7 jours d’avant : {{ $releves['avant'] ?: 'aucun' }}.</p>
            </li>
        @endif
    </ul>
</section>
