@use('App\Support\AdressesPubliques')
@props(['etat', 'site'])
@if ($etat === 'prete')
    <p><a class="lien-compte" href="{{ AdressesPubliques::absolue('partage/affiche/'.$site->public_number.'/') }}" target="_blank" rel="noopener">Imprimer l’affiche de votre école</a></p>
@elseif ($etat === 'a_confirmer')
    <p class="indication">L’affiche à imprimer sera disponible après la confirmation de la page par la direction.</p>
@endif
