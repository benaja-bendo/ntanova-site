@props(['groupes'])
@use('App\Actions\Trafic\LireTrafic')
@foreach ($groupes as $titre => $lignes)
    <h3>{{ $titre }}</h3>
    <ul class="liste-nombres">
        @foreach ($lignes as $nom => $nombre)
            <li><span>{{ $nom }}</span><strong>{{ LireTrafic::enNombre($nombre) }} {{ $nombre === 1 ? 'clic' : 'clics' }}</strong></li>
        @endforeach
    </ul>
@endforeach
<p class="indication">Un clic indique une intention. Une même personne peut cliquer plusieurs fois. Lire en faisant défiler la page ne compte pas comme un clic.</p>
