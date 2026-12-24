{{-- Le chemin vers « À traiter » d'un écran ouvert par le menu. Ouvert depuis la liste, le lien du haut ramène déjà au bon endroit. --}}
@unless (\App\Support\Demandes\Place::portee(request()))
    <a class="lien-compte" href="{{ route('admin') }}">À traiter</a>{{ $slot }}
@endunless
