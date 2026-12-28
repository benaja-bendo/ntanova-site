@use('App\Actions\Recherche\Criteres')
{{-- Chaque critère se retire seul, même quand son choix n’existe plus dans les filtres. --}}
@php
    $actifs = [];
    foreach (Criteres::FACETTES as $cle => $libelle) {
        foreach ($criteres->choix($cle) as $code) {
            $actifs[] = [$libelle, $filtres[$cle][$code] ?? $code, [$cle => implode(',', array_diff($criteres->choix($cle), [$code])) ?: null]];
        }
    }
    if ($rayon = (int) $criteres->valeur('rayon')) $actifs[] = ['Distance', 'À moins de '.($rayon / 1000).' km', ['rayon' => null]];
    if ($criteres->valeur('cadre')) $actifs[] = ['Zone', 'Zone de la carte', ['cadre' => null]];
@endphp
@if($actifs)
    <div class="criteres-actifs">
        @foreach($actifs as [$libelle, $nom, $sans])
            <a href="{{ $criteres->affiner($sans) }}"><span class="hors-ecran">Retirer {{ $libelle }} :</span>{{ $nom }}<x-public.icone nom="fermer"/></a>
        @endforeach
        <a class="tout-effacer" href="{{ $criteres->affiner(array_fill_keys([...array_keys(Criteres::FACETTES), 'rayon', 'cadre'], null)) }}">Effacer les filtres</a>
    </div>
@endif
