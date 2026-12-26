<x-mise-en-page :titre="$titre">
    <p>{{ $phrase }}</p>
    @if ($envoi)<p><strong>Ce que vous veniez d’envoyer n’a pas été pris en compte.</strong></p>@endif
    <p>Ce que vous aviez envoyé avant reste conservé. Pour en savoir plus, demandez à la direction de l’école.</p>
    <p><x-ui.bouton href="{{ $suite['url'] }}">{{ $suite['libelle'] }}</x-ui.bouton></p>
</x-mise-en-page>
