@use(App\Actions\Messages\Formulaire)
@if($fiche)
    <div class="panneau ed-destination">
        <span class="note">Fiche nº {{ $fiche['numero'] }}</span>
        <strong>{{ $fiche['nom'] }}</strong>
        @if($fiche['lieu'])<span>{{ $fiche['lieu'] }}</span>@endif
        @if($choix ?? null)<span>Votre choix : {{ $choix['libelle'] }}</span>@endif
        <a class="lien-icone" href="{{ $fiche['lien'] }}">Relire la fiche</a>
    </div>
@endif

@if(! $ouvertes)
    <p class="alerte">Les formulaires de NTanova sont actuellement fermés. Aucun message ne peut être envoyé depuis cette page.</p>
@else
    <form method="post" class="ed-formulaire panneau" action="{{ route($nature === 'contact' ? 'contact.envoyer' : 'contribuer.envoyer') }}"
        data-formulaire-public data-brouillon="{{ $brouillon }}" autocomplete="off">
        @csrf
        <input type="hidden" name="nature" value="{{ $nature }}">
        <input type="hidden" name="envoi" value="{{ $cle }}">
        <input type="hidden" name="revision" value="{{ $revision }}">
        <input type="hidden" name="origine" value="{{ is_string($valeurs['origine'] ?? null) && isset(Formulaire::ORIGINES[$valeurs['origine']]) ? $valeurs['origine'] : 'direct' }}">
        @if($fiche)<input type="hidden" name="fiche" value="{{ $fiche['numero'] }}">@endif
        @if($motif)<input type="hidden" name="motif" value="{{ $valeurs['motif'] }}">@endif
        @foreach($choix['codes'] ?? [] as $champ => $code)<input type="hidden" name="{{ $champ }}" value="{{ $code }}">@endforeach
        <label class="hors-ecran" aria-hidden="true">Laissez ce champ vide<input name="siteWeb" autocomplete="off" tabindex="-1"></label>
        @if($erreurs)
            <div class="alerte" role="alert" data-erreurs tabindex="-1" autofocus>
                <strong>Votre message n’a pas été confirmé.</strong>
                <ul class="ed-liste">
                    @foreach($erreurs as $champ => $raison)
                        <li>
                            @if(isset(Formulaire::LIBELLES[$champ]))
                                <a href="#{{ $champ }}">{{ Formulaire::LIBELLES[$champ] }}</a> · {{ $raison }}
                            @else
                                {{ $raison }}
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
        <div class="alerte" data-reprendre hidden>
            <p>Un brouillon de cette démarche est disponible dans cet onglet.</p>
            <div class="actions">
                <button class="bouton" type="button" data-restaurer>Reprendre mon texte</button>
                <button class="bouton secondaire" type="button" data-effacer>Effacer le brouillon</button>
            </div>
        </div>
        <p class="note">Tous les champs sont nécessaires sauf mention «&nbsp;facultatif&nbsp;». N’indiquez aucun nom d’enfant, mot de passe ou document d’identité.</p>
        @switch($nature)
            @case('contact')
                @include('editorial.champ', ['nom'=>'sujet', 'liste'=>Formulaire::SUJETS, 'facultatif'=>true])
                @if(($valeurs['motif'] ?? '') === 'liaison')
                    @include('editorial.champ', ['nom'=>'code', 'aide'=>'Quatre chiffres inscrits sur la fiche de liaison.'])
                @endif
                @include('editorial.champ', ['nom'=>'message','lignes'=>6, 'aide'=>'Le formulaire ne reçoit aucune pièce jointe.'])
                @break
            @case('absente')
                @include('editorial.champ', ['nom'=>'nomEcole'])
                @include('editorial.champ', ['nom'=>'ville'])
                @include('editorial.champ', ['nom'=>'repere', 'facultatif'=>true, 'aide'=>'Par exemple, en face du marché ou après le dispensaire.'])
                <fieldset id="niveaux" tabindex="-1">
                    <legend>Niveaux proposés <span class="note">(facultatif)</span></legend>
                    <div class="ed-cases">
                        @foreach(Formulaire::NIVEAUX as $lettre => $niveau)
                            <label><input type="checkbox" name="niveaux[]" value="{{ $lettre }}" @checked(in_array($lettre, $valeurs['niveaux'] ?? [], true))>{{ $niveau }}</label>
                        @endforeach
                    </div>
                </fieldset>
                @include('editorial.champ', ['nom'=>'autreChose', 'lignes'=>3, 'facultatif'=>true])
                <label class="ed-case"><input id="deLEcole" type="checkbox" name="deLEcole" value="1" @checked($valeurs['deLEcole'] ?? false)>Je fais partie de cet établissement (facultatif)</label>
                @break
            @case('erreur')
                @unless($fiche) @include('editorial.champ', ['nom'=>'nomEcole', 'aide'=>'Précisez la localité pour éviter les confusions.']) @endunless
                @include('editorial.champ', ['nom'=>'information', 'liste'=>Formulaire::INFORMATIONS])
                @include('editorial.champ', ['nom'=>'correction', 'lignes'=>5])
                @include('editorial.champ', ['nom'=>'source', 'liste'=>Formulaire::SOURCES, 'facultatif'=>true])
                @break
            @case('retrait')
                @include('editorial.retrait')
                @break
        @endswitch

        @include('editorial.reponse')
        <p class="note">Seule l’administration de NTanova reçoit ce message. Nous le conservons douze mois après clôture, trente jours s’il est indésirable. <a href="{{ route('confidentialite') }}/#ce-que-nous-gardons">Vos données personnelles</a>.</p>
        <p class="note" role="status" data-etat-brouillon></p>
        <div class="actions">
            <button type="submit" class="bouton">{{ $renouveler ? 'Envoyer comme nouveau message' : 'Envoyer à NTanova' }}</button>
            <button type="button" class="ed-retour" data-abandonner hidden>Effacer ma saisie</button>
        </div>
    </form>
@endif
