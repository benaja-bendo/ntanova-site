@use(App\Actions\Messages\Formulaire)
@php
    $max = Formulaire::LONGUEURS[$nom] ?? null;
    $obligatoire = ! ($facultatif ?? false) && $nom !== 'coordonnee';
    $valeur = $valeurs[$nom] ?? '';
    $erreur = $erreurs[$nom] ?? null;
    $description = implode(' ', array_filter([
        isset($aide) ? 'aide-'.$nom : null,
        $erreur ? 'erreur-'.$nom : null,
    ]));
@endphp
<div class="ed-champ" @if($nom === 'coordonnee') data-coordonnee @endif>
    <div>
        <label for="{{ $nom }}">{{ Formulaire::LIBELLES[$nom] }}</label>
        @if($facultatif ?? false)<span class="note">(facultatif)</span>@endif
    </div>
    @isset($aide)<p class="note" id="aide-{{ $nom }}">{{ $aide }}</p>@endisset
    @isset($liste)
        <select id="{{ $nom }}" name="{{ $nom }}" @required($obligatoire)
            @if($description) aria-describedby="{{ $description }}" @endif @if($erreur) aria-invalid="true" @endif>
            <option value="">Choisir</option>
            @foreach($liste as $cleChoix => $libelleChoix)
                <option value="{{ $cleChoix }}" @selected($valeur === $cleChoix)>{{ $libelleChoix }}</option>
            @endforeach
        </select>
    @elseif(isset($lignes))
        <textarea id="{{ $nom }}" name="{{ $nom }}" rows="{{ $lignes }}" maxlength="{{ $max }}" @required($obligatoire)
            @if($description) aria-describedby="{{ $description }}" @endif @if($erreur) aria-invalid="true" @endif>{{ $valeur }}</textarea>
        <span class="note">{{ $max }} caractères maximum</span>
    @else
        <input id="{{ $nom }}" name="{{ $nom }}" type="text" maxlength="{{ $max }}" value="{{ $valeur }}" @required($obligatoire)
            @if($nom === 'code') inputmode="numeric" pattern="[0-9]{4}" @endif
            @if($description) aria-describedby="{{ $description }}" @endif @if($erreur) aria-invalid="true" @endif>
    @endisset
    @if($erreur)<p class="ed-erreur" id="erreur-{{ $nom }}">{{ $erreur }}</p>@endif
</div>
