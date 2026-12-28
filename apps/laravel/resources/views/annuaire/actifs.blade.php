@use('App\Actions\Recherche\Criteres')
{{-- Chaque critère se retire seul, même quand son choix n’existe plus dans les filtres. --}}
@php
    $actifs = [];
    foreach (Criteres::FACETTES as $cle => $libelle) {
        foreach ($criteres->choix($cle) as $code) {
            $actifs[] = [$libelle, $filtres[$cle][$code] ?? $code, [$cle => implode(',', array_diff($criteres->choix($cle), [$code])) ?: null]];
        }
    }
    $rayon = (int) $criteres->valeur('rayon');
    $zone = $criteres->valeur('cadre');
    $visibles = $actifs || $rayon || $zone;
@endphp
{{-- Là où les distances se calculent, la pastille du rayon attend, masquée : le lecteur peut le choisir sur place. --}}
@if($visibles || $proximite)
    <div class="criteres-actifs" @if(!$visibles) hidden @endif>
        @foreach($actifs as [$libelle, $nom, $sans])
            <a href="{{ $criteres->affiner($sans) }}"><span class="hors-ecran">Retirer {{ $libelle }} :</span>{{ $nom }}<x-public.icone nom="fermer"/></a>
        @endforeach
        @if($rayon || $proximite)
            <a data-pastille-rayon data-sans-rayon href="{{ $criteres->affiner(['rayon' => null]) }}" @if(!$rayon) hidden @endif><span class="hors-ecran">Retirer Distance :</span><span data-distance-choisie>À moins de {{ $rayon / 1000 }} km</span><x-public.icone nom="fermer"/></a>
        @endif
        @if($zone)
            <a href="{{ $criteres->affiner(['cadre' => null]) }}"><span class="hors-ecran">Retirer Zone :</span>Zone de la carte<x-public.icone nom="fermer"/></a>
        @endif
        <a class="tout-effacer" data-sans-rayon href="{{ $criteres->affiner(array_fill_keys([...array_keys(Criteres::FACETTES), 'rayon', 'cadre'], null)) }}">Effacer les filtres</a>
    </div>
@endif
