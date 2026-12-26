{{-- Ce que la dernière décision a ouvert, gardé à portée quand le relevé suivant est déjà là. --}}
@if (session('suite'))
    @php([$suite, $adresse] = session('suite'))
    <p class="ma-page-barre"><x-ui.bouton href="{{ $adresse }}" :second="isset($item)">{{ $suite }}</x-ui.bouton></p>
@endif
