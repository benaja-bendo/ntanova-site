@use('App\Support\Enseignement')
@if ($debut = Enseignement::debutGroupe($groupe))
    <p>{{ $debut }}</p>
@endif
@if(!empty($groupe['ends_on']))
    <p>{{ $groupe['ends_on'] < now('Africa/Brazzaville')->toDateString() ? 'Terminé le' : 'Fin le' }} {{ Enseignement::date($groupe['ends_on']) }}</p>
@endif
@forelse (Enseignement::semaine($groupe['slots'] ?? []) as $phrase)
    <p>{{ $phrase }}</p>
@empty
    <p>Horaires à confirmer avec l’établissement.</p>
@endforelse
<p class="indication">{{ ($groupe['full'] ?? false) ? 'Groupe complet' : 'Places à confirmer' }}</p>
