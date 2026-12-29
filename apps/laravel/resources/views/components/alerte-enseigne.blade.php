@props(['item'])
{{-- Un numéro peint sur l'enseigne se lit aussi sur la photo : NTanova seule voit cet avertissement, avant de publier. --}}
@if ($item->evidence['numero_enseigne'] ?? false)
    <x-ui.message><strong>Regarde l’enseigne.</strong> Un numéro visible sur la photo sera public.</x-ui.message>
@endif
