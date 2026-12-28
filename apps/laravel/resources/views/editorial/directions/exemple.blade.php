@use('App\Support\Enseignement')
@php
    $periode = $exemple['frais'][0];
    $tarif = $periode['lignes'][0];
    $horaire = $exemple['horaires'][0];
@endphp
<figure class="di-exemple">
    <div class="di-facade">
        <p>Exemple fictif</p>
        <img src="/dessins/demo-facade.svg" width="360" height="220" alt="">
    </div>
    <figcaption>
        <h2>{{ $exemple['nom'] }}</h2>
        <p class="note">{{ $exemple['lieu'] }} · {{ $exemple['niveaux'] }}</p>
        <dl>
            <div><dt>Frais de {{ $tarif['intitule'] }}, {{ $periode['annee'] }}</dt><dd>{{ $tarif['scolarite'] }}</dd></div>
            <div><dt>Inscription en {{ $tarif['intitule'] }}</dt><dd class="di-manque">{{ $tarif['annexes']['Inscription'] }}</dd></div>
            <div><dt>Horaires, {{ $horaire['classes'] }}</dt><dd>{{ $horaire['heures'] }}</dd></div>
            <div><dt>Repère</dt><dd>{{ $exemple['repere'] }}</dd></div>
        </dl>
        <p class="note">Les frais ne paraissent qu’avec l’accord daté de la direction. Ici, un accord imaginaire du {{ Enseignement::date($periode['accord']) }}.</p>
    </figcaption>
</figure>
