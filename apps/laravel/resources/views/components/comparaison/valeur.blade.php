@props(['valeur', 'vide' => 'Non renseigné', 'morceaux' => null, 'marque' => 'ins'])
@if ($valeur === null)
    <p class="indication">{{ $vide }}</p>
@elseif ($morceaux)
    <p class="comparaison-texte">{!! implode('', array_map(fn (array $m): string => $m[1] ? "<{$marque}>".e($m[0])."</{$marque}>" : e($m[0]), $morceaux)) !!}</p>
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
