@use('App\Support\Enseignement')
@if(!empty($groupe['starts_on']))
    <p>Début le {{ Enseignement::date($groupe['starts_on']) }}</p>
@endif
@if(!empty($groupe['ends_on']))
    <p>Fin le {{ Enseignement::date($groupe['ends_on']) }}</p>
@endif
@forelse ($groupe['slots'] ?? [] as $creneau)
    <p>{{ Enseignement::JOURS[$creneau['day']] }} de {{ str_replace(':',' h ',$creneau['start']) }} à {{ str_replace(':',' h ',$creneau['end']) }}</p>
@empty
    <p>Horaires à confirmer avec l’établissement.</p>
@endforelse
<p class="indication">{{ ($groupe['full'] ?? false) ? 'Groupe complet' : 'Places à confirmer' }}</p>
