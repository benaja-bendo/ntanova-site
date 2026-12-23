@props(['comparaison'])
{{-- Ce qu'une demande change sur la page, champ par champ. Le texte arrive déjà écrit avec des mots, sans rien de privé pour une école. --}}
@php(['sens' => $sens, 'titres' => $titres, 'lignes' => $lignes, 'dates' => $dates, 'notes' => $notes] = $comparaison)
<div class="comparaison">
    @if ($sens === 'changer')
        @foreach ($lignes as $ligne)
            <section>
                <h4>{{ $ligne['champ'] }}</h4>
                <dl class="comparaison-cotes">
                    <div><dt>{{ $titres['avant'] }}</dt><dd><x-comparaison.valeur :valeur="$ligne['avant']" vide="Non renseigné"/></dd></div>
                    <div class="comparaison-propose"><dt>{{ $titres['apres'] }}</dt><dd><x-comparaison.valeur :valeur="$ligne['apres']" vide="Ne figurera plus sur la page"/></dd></div>
                </dl>
            </section>
        @endforeach
        @if ($lignes === [])
            <p>{{ $dates ? 'Seule la date change.' : 'Cette demande ne change rien sur la page.' }}</p>
        @endif
    @else
        @if ($sens !== 'retirer')
            <p><strong>{{ $titres['avant'] }}</strong><br>{{ $titres['vide'] }}</p>
        @endif
        <div @class(['comparaison-propose' => $sens !== 'retirer', 'comparaison-retrait' => $sens === 'retirer'])>
            <h4>{{ $sens === 'retirer' ? $titres['retrait'] : $titres['apres'] }}</h4>
            <dl>
                @foreach ($lignes as $ligne)
                    <div><dt>{{ $ligne['champ'] }}</dt><dd><x-comparaison.valeur :valeur="$sens === 'retirer' ? $ligne['avant'] : $ligne['apres']"/></dd></div>
                @endforeach
            </dl>
        </div>
    @endif
    @if ($dates && $dates['apres'] !== '')
        <p class="indication">Date affichée : {{ $dates['apres'] }}.@if ($dates['avant'] !== '') Avant : {{ $dates['avant'] }}.@endif</p>
    @endif
    @foreach ($notes as $note)
        <p class="indication">{{ $note }}</p>
    @endforeach
</div>
