@props(['desaccord'])
@use('App\Actions\Gouvernance\DesaccordOuvert')
{{-- Dit à l'école avant qu'elle envoie, jamais après seulement. Un retrait urgent passe toujours : il n'affiche pas cette phrase. --}}
@if ($desaccord)<x-ui.message data-avant-envoi>{{ DesaccordOuvert::AVANT_ENVOI }}</x-ui.message>@endif
