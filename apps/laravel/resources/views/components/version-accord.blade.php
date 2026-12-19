@props(['item'])
<p><strong>{{ $item->section->titre() }} · version {{ $item->edition }}</strong></p>
@foreach ($item->lignes() as $ligne)
    <p>{{ $ligne }}</p>
@endforeach
<p>Accord donné dans l’espace école le {{ $item->agreed_at->copy()->timezone('Africa/Brazzaville')->translatedFormat('j F Y à H\\hi') }}.</p>
<p>{{ \App\Models\PublicationAgreement::LIBELLES[$item->status] }}</p>
