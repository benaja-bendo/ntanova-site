{{-- Quatre démarches distinctes : NTanova, une erreur ou un retrait, la direction, et la recherche autour. --}}
<footer class="fiche-suite">
    <div>
        <h2>Une question ?</h2>
        <a href="{{ $cheminContact }}">Demander une précision à NTanova</a>
        @if($site->city)<a href="{{ $racine }}/ecoles/{{ Str::slug($site->city) }}/">Autres écoles à {{ $site->city }}</a>@endif
    </div>
    <div>
        <h2>Une erreur ?</h2>
        <a href="{{ $racine }}/contribuer/?type=erreur&amp;ecole={{ $numero }}&amp;depuis=fiche">Signaler une erreur à NTanova</a>
        <a href="{{ $racine }}/contribuer/?type=retrait&amp;ecole={{ $numero }}&amp;depuis=fiche">Demander un retrait</a>
    </div>
    <div>
        <h2>Vous dirigez cette école ?</h2>
        <a href="{{ route('representation.index', ['numero'=>$numero]) }}">Je représente cette école</a>
        <a href="{{ config('espaces.hotes') ? route('ecole.entree') : route('mon-compte') }}">Accéder à mon école</a>
        @if(App\Support\ServicesScolaires::actif())
            <a href="{{ route('scolarite.demandes', ['numero'=>$numero]) }}">Rejoindre cette école</a>
        @endif
        <p class="note">NTanova vérifie les demandes d’accès.</p>
    </div>
</footer>
