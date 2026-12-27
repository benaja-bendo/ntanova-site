@props(['sites'])
{{-- Le rôle est toujours là, l'espace de l'école est fermé : le dire, au lieu d'une liste vide. --}}
@foreach ($sites as $site)
    <p><strong>{{ $site->institution->name }}</strong> · {{ $site->nomEtVille() }}<br>
        L’espace de cette école est fermé pour le moment. Votre rôle est gardé. <a href="{{ route('aide.index') }}">Demander de l’aide</a></p>
@endforeach
