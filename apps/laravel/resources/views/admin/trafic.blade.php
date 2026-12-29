@use('App\Actions\Trafic\LireTrafic')
@use('App\Support\Enseignement')
@php
    $court = fn ($jour): string => $jour->locale('fr')->isoFormat('D MMM');
@endphp
<x-mise-en-page titre="Trafic">
    <x-ui.filtres :choix="array_combine(LireTrafic::PERIODES, array_map(fn (int $jours): string => $jours.' jours', LireTrafic::PERIODES))" tout="" :actif="$periode" nom="Choisir la période"
        :adresses="array_combine(LireTrafic::PERIODES, array_map(fn (int $jours): string => route('admin.trafic.index', ['periode' => $jours]), LireTrafic::PERIODES))"/>
    <p class="indication">Du {{ Enseignement::date($debut) }} au {{ Enseignement::date($fin) }}</p>
    <p class="phrase-trafic"><strong>{{ $phrase['titre'] }}</strong> {{ $phrase['detail'] }}</p>
    <p class="indication">Aujourd’hui, pour l’instant : {{ $aujourdhui === 0 ? 'aucune page vue' : LireTrafic::enVues($aujourdhui) }}.</p>

    @if ($courbe)
        <figure class="courbe" aria-labelledby="titre-courbe">
            <figcaption id="titre-courbe">Pages vues par jour</figcaption>
            <div class="courbe-cadre">
                <div class="courbe-echelle" aria-hidden="true"><span>{{ LireTrafic::enNombre($courbe['haut']) }}</span><span>{{ LireTrafic::enNombre(intdiv($courbe['haut'], 2)) }}</span><span>0</span></div>
                <div class="courbe-dessin" role="img" aria-label="Le plus haut : {{ LireTrafic::enVues($courbe['sommet']['vues']) }} le {{ Enseignement::date($courbe['sommet']['jour']) }}. Hier : {{ LireTrafic::enVues($courbe['dernier']['vues']) }}.">
                    <svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
                        <path class="courbe-regle" d="M0 0H100M0 50H100M0 100H100"/>
                        <polygon class="courbe-fond" points="0,100 {{ $courbe['trait'] }} 100,100"/>
                        <polyline class="courbe-trait" points="{{ $courbe['trait'] }}"/>
                    </svg>
                    @foreach ($courbe['points'] as $point)
                        <span @class(['courbe-jour', 'au-debut' => $point['x'] < 25, 'a-la-fin' => $point['x'] > 75]) style="left:{{ $point['x'] }}%;--large:{{ round(100 / $courbe['points']->count(), 2) }}cqi" data-dit="{{ $court($point['jour']) }} · {{ LireTrafic::enVues($point['vues']) }}" aria-hidden="true"></span>
                    @endforeach
                    <span class="courbe-point" style="left:{{ $courbe['sommet']['x'] }}%;top:{{ $courbe['sommet']['y'] }}%" aria-hidden="true"></span>
                    @if ($courbe['dernier']['x'] !== $courbe['sommet']['x'])<span class="courbe-point" style="left:{{ $courbe['dernier']['x'] }}%;top:{{ $courbe['dernier']['y'] }}%" aria-hidden="true"></span>@endif
                </div>
                <div class="courbe-dates" aria-hidden="true"><span>{{ $court($courbe['points']->first()['jour']) }}</span><span>{{ $court($courbe['points'][intdiv($courbe['points']->count(), 2)]['jour']) }}</span><span>{{ $court($courbe['dernier']['jour']) }}</span></div>
            </div>
            <p>Le plus haut : <strong>{{ LireTrafic::enVues($courbe['sommet']['vues']) }}</strong> le {{ Enseignement::date($courbe['sommet']['jour']) }}. Hier : <strong>{{ LireTrafic::enVues($courbe['dernier']['vues']) }}</strong>.</p>
        </figure>
    @elseif ($total > 0)
        <p>Trop peu de jours pour dessiner une courbe.</p>
    @endif
    @if ($jours->isNotEmpty())
        <details class="detail-fiche" @if (! $courbe) open @endif>
            <summary>Jour par jour</summary>
            <ul class="liste-nombres">
                @foreach ($jours as $jour)<li><span>{{ Enseignement::date($jour['jour']) }}</span><strong>{{ LireTrafic::enVues($jour['vues']) }}</strong></li>@endforeach
            </ul>
        </details>
    @endif

    @if ($total > 0)
        <h2>Les pages les plus vues</h2>
        <ol class="liste-nombres">
            @foreach ($pages as $page)
                <li><span>@if ($page['adresse'])<a href="{{ $page['adresse'] }}">{{ $page['nom'] }}</a>@else{{ $page['nom'] }}@endif @if ($page['lieu'])<span class="indication">{{ $page['lieu'] }}</span>@endif</span><strong>{{ LireTrafic::enVues($page['vues']) }}</strong></li>
            @endforeach
        </ol>
        <h2>Ce qui a été ouvert ou touché</h2>
        <ul class="liste-nombres">
            @foreach ($nombres as $nom => $dit)<li><span>{{ $nom }}</span><strong>{{ $dit }}</strong></li>@endforeach
        </ul>
    @endif

    @if ($passages)
        <h2>D’une étape à la suivante</h2>
        <p class="indication">Passages comptés avec accord dans un même onglet. La participation est facultative. Chaque ligne compte une paire d’étapes.</p>
        <ol class="liste-nombres">
            @foreach ($passages as $paire => $fois)
                <li><span>{{ $paire }}</span><strong>{{ LireTrafic::enNombre($fois) }} fois</strong></li>
            @endforeach
        </ol>
    @endif
    @if ($clics)
        <h2>Sur les pages d’école</h2>
        <x-ui.clics-fiche :groupes="$clics"/>
    @endif

    @foreach (['Recherches sans aucune école' => $sansResultat, 'Recherches les plus fréquentes' => $recherches] as $titre => $liste)
        <h2>{{ $titre }}</h2>
        @if ($liste->isEmpty())
            <x-ui.vide>{{ $loop->first ? 'Aucune recherche n’est restée sans réponse sur ces jours.' : 'Aucune recherche comptée sur ces jours.' }}</x-ui.vide>
        @else
            <ol class="liste-nombres">
                @foreach ($liste as $recherche)<li><span>{{ $recherche['mots'] }}</span><strong>{{ LireTrafic::enNombre($recherche['fois']) }} fois</strong></li>@endforeach
            </ol>
        @endif
    @endforeach

    <p class="indication">Une page rouverte compte une fois de plus. Les robots connus ne comptent pas. D’une recherche, NTanova garde seulement les mots que l’annuaire connaît déjà.</p>
</x-mise-en-page>
