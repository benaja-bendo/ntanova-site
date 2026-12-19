@props(['debut'=>null,'fin'=>null])
@if ($debut)<p>Début le {{ $debut->copy()->timezone('Africa/Brazzaville')->format('d/m/Y à H:i') }}.</p>@endif
@if ($fin)<p>Fin le {{ $fin->copy()->timezone('Africa/Brazzaville')->format('d/m/Y à H:i') }}.</p>@endif
