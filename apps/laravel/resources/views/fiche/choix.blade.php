@use('App\Support\Enseignement')
{{-- Ce que la personne a choisi dans la recherche, dit avant tout le reste. Un choix disparu s'explique, il ne se remplace pas. --}}
<div class="cadre">
    @if($indisponible)
        <p class="alerte" role="status"><strong>Ce choix n’est plus disponible à cette adresse.</strong> <a href="{{ $cheminPage }}#cours">Voir ce que l’établissement propose aujourd’hui</a></p>
    @else
        <section class="choix-recu" aria-label="Votre sélection">
            <div class="choix-tete">
                <p class="etiquette"><x-public.icone nom="livre"/>Votre sélection sur ce site</p>
                <a class="lien-icone" href="{{ $cheminPage }}">Tout voir<span class="hors-ecran"> sur cette page</span><x-public.icone nom="fermer"/></a>
            </div>
            @if($detail)
                @include('fiche.formation', ['formation' => $detail, 'selectionnee' => true])
            @else
                <h2>{{ $classe }}</h2>
                @if($placesDuChoix)
                    <div class="places-du-choix">
                        @foreach($placesDuChoix as $annonce)
                            <p><span class="hors-ecran">Places annoncées : </span>@unless($annonce['exacte'])<strong>{{ $annonce['classe'] }}</strong> · @endunless<strong @class(['complet' => $annonce['complet']])>{{ $annonce['etat'] }}</strong>@if($annonce['precision']) · {{ $annonce['precision'] }}@endif</p>
                            <p class="note">{{ Enseignement::provenance($annonce['source'] ?? null) }}, le {{ Enseignement::date($annonce['date']) }}.</p>
                        @endforeach
                    </div>
                @endif
                <p>{{ $consigne }}</p>
            @endif
            @if($fraisDuChoix)
                @include('fiche.grille', ['grille' => $fraisDuChoix])
            @elseif($renvoiFrais)
                <p class="renvoi-frais">{{ $renvoiFrais['phrase'] }} <a href="#frais">{{ $renvoiFrais['lien'] }}</a></p>
            @endif
        </section>
    @endif
</div>
