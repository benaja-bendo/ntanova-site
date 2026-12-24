@props(['item'])
{{-- Un numéro peint sur l'enseigne se lit aussi sur la photo : NTanova seule voit cet avertissement, avant de publier. --}}
@if ($item->evidence['numero_enseigne'] ?? false)
    <x-ui.message><strong>Regarde l’enseigne.</strong> Le relais y a lu un numéro : s’il se voit sur la photo, tout le monde pourra l’appeler.</x-ui.message>
@endif
