@use('App\Actions\Pages\FraisPublics')
{{-- Un relais par ligne : son nom, ce qui a été accepté, et ce qu'il reste à lui verser, aligné à droite. --}}
<ul class="lignes-relais">
    @foreach ($lignes as $un)
        <li>
            <a href="{{ route('admin.relais.voir', $un) }}">
                <span><strong>{{ $un->name }}</strong>
                    @if ($decider)<span class="indication">{{ $un->decides === 0 ? 'Aucun relevé décidé' : ($un->acceptes < 2 ? $un->acceptes.' accepté' : $un->acceptes.' acceptés').' sur '.($un->decides < 2 ? $un->decides.' décidé' : $un->decides.' décidés') }}</span>@endif</span>
                @if ($decider)<b @class(['rien' => $un->reste === 0])>{{ FraisPublics::argent($un->reste) }}</b>@endif
            </a>
        </li>
    @endforeach
</ul>
