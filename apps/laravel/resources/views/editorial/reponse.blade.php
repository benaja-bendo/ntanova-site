@use(App\Actions\Messages\Formulaire)
<fieldset class="ed-reponse" id="reponse" tabindex="-1" @if(isset($erreurs['reponse'])) aria-describedby="erreur-reponse" @endif>
    <legend>{{ $nature === 'retrait' ? 'Comment pouvons-nous vous joindre pour vérifier votre demande ?' : 'Souhaitez-vous une réponse ?' }}@if($nature === 'absente') <span class="note">(facultatif)</span>@endif</legend>
    @foreach(Formulaire::REPONSES as $canal => $titre)
        @continue($nature === 'retrait' && $canal === 'non')
        <label class="ed-case">
            <input type="radio" name="reponse" value="{{ $canal }}" @required($nature !== 'absente') @checked(($valeurs['reponse'] ?? '') === $canal)>{{ $titre }}
        </label>
    @endforeach
    @if(isset($erreurs['reponse']))<p id="erreur-reponse" class="ed-erreur">{{ $erreurs['reponse'] }}</p>@endif
</fieldset>
@include('editorial.champ', ['nom'=>'coordonnee', 'aide'=>$nature === 'retrait' ? 'Indiquez le numéro ou l’adresse correspondant à votre choix.' : 'À remplir uniquement pour recevoir une réponse.'])
@unless($nature === 'absente') @include('editorial.champ', ['nom'=>'nomPersonne','facultatif'=>true]) @endunless
