@use('App\Support\Enseignement')
<h3>{{ $dossier['school_year'] }}</h3>
@foreach($dossier['steps'] as $etape)
    <p data-etape @class(['note' => $etape['etat'] === 'Terminé'])>
        {{ $etape['nom'] }}
        @if($etape['etat'] === 'En ce moment') · <strong>En ce moment</strong> @elseif($etape['etat']) · {{ $etape['etat'] }} @endif
        @if($etape['dates']) · {{ $etape['dates'] }} @endif
    </p>
@endforeach
@if($dossier['on_site_only'] ?? false)<p>Dépôt sur place uniquement.</p>@endif
@if(!empty($dossier['where_to_apply']))<p>{{ $dossier['where_to_apply'] }}</p>@endif
@if(!empty($dossier['documents']))
    <strong>Pièces demandées</strong>
    <ul>@foreach($dossier['documents'] as $piece)<li>{{ $piece }}</li>@endforeach</ul>
@endif
<p class="note">{{ Enseignement::provenance($dossier['source'] ?? null) }}, le {{ Enseignement::date($dossier['declared_on']) }}.</p>
