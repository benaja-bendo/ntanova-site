@use('App\Support\Enseignement')
{{-- Scolarité, inscription, cantine : chaque montant sur sa ligne, jamais additionné. --}}
@foreach($grille as $periode)
    <p class="grille-annee">Année scolaire {{ $periode['annee'] ?? 'à confirmer' }}</p>
    <dl class="grille">
        @foreach($periode['lignes'] as $ligne)
            <div>
                <dt>{{ $ligne['intitule'] }}</dt>
                <dd><strong>{{ $ligne['scolarite'] }}</strong>@if($ligne['mois'])<span class="note">{{ $ligne['mois'] }}</span>@endif</dd>
            </div>
            @foreach($ligne['annexes'] as $nomAnnexe => $montant)
                <div class="annexe"><dt>{{ $nomAnnexe }}</dt><dd>{{ $montant }}</dd></div>
            @endforeach
            @if($ligne['conditions'])<div class="annexe conditions"><dt class="hors-ecran">Conditions</dt><dd>{{ $ligne['conditions'] }}</dd></div>@endif
        @endforeach
    </dl>
    <p class="note">Publication autorisée le {{ Enseignement::date($periode['accord']) }}.</p>
@endforeach
