@props(['item', 'ecole' => false])
<p><strong>{{ $item->section->titre() }} · version {{ $item->edition }}</strong></p>
@foreach ($item->lignes() as $ligne)
    <p>{{ $ligne }}</p>
@endforeach
<p>Accord donné dans l’espace école le {{ $item->agreed_at->copy()->timezone('Africa/Brazzaville')->translatedFormat('j F Y à H\\hi') }}.</p>
@if(isset($item->payload['fin']))<p>Dernier jour autorisé · {{ App\Support\Enseignement::date($item->payload['fin']) }}</p>@endif
<p><span class="pastille-etat {{ $item->pastille() }}">{{ $item->etat($ecole) }}</span></p>
