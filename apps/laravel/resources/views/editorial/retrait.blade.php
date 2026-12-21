@use(App\Actions\Messages\Formulaire)
@unless($fiche)
    @include('editorial.champ', ['nom'=>'nomEcole','aide'=>'Indiquez le nom et la localité ou le numéro public à six chiffres.'])
@endunless
@include('editorial.champ', ['nom'=>'aRetirer','liste'=>Formulaire::RETRAITS])
@include('editorial.champ', ['nom'=>'precision','facultatif'=>true,'lignes'=>4,'aide'=>'Dites où se trouve l’information. Ne recopiez pas de numéro personnel.'])
<p class="alerte">Nous vérifions avec vous que la demande vous concerne. Aucune pièce d’identité n’est demandée par défaut. NTanova s’engage à agir dans sa base sous sept jours et à demander la mise à jour sans attendre. Nous vous indiquons le résultat après vérification sur le site. <a href="{{ route('confidentialite') }}/#droits">Voir les étapes</a>.</p>
