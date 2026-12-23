@props(['valeur', 'vide' => 'Non renseigné'])
@if ($valeur === null)
    <p class="indication">{{ $vide }}</p>
@elseif (is_string($valeur))
    <p class="comparaison-texte">{{ $valeur }}</p>
@elseif (isset($valeur['image']))
    <p><img src="{{ $valeur['image'] }}" alt="Image à comparer"></p>
@else
    <ul>
        @foreach ($valeur as $texte)
            <li>{{ $texte }}</li>
        @endforeach
    </ul>
@endif
