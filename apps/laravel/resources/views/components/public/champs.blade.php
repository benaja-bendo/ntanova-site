@props(['criteres'=>null,'accueil'=>false])
<div class="champs-annuaire">
    <label for="q">École, niveau ou formation
        <span class="champ-icone">
            <x-public.icone nom="recherche"/>
            <input id="q" type="search" name="q" value="{{ $criteres?->valeur('q') }}" placeholder="Primaire, anglais…" maxlength="100" autocomplete="off" list="idees">
        </span>
    </label>
    <datalist id="idees">
        @unless($accueil)
            @foreach(['Maternelle','Primaire','Collège','Lycée','Anglais','Cours du soir','Informatique','Menuiserie','Gestion'] as $idee)<option value="{{ $idee }}"></option>@endforeach
        @endunless
    </datalist>
    <label for="ou">Ville ou quartier
        <span class="champ-icone">
            <x-public.icone nom="lieu"/>
            <input id="ou" type="search" name="ou" value="{{ $criteres?->valeur('ou') }}" placeholder="{{ $accueil ? 'Ex. Tié-Tié' : 'Ex. Moungali' }}" maxlength="120" autocomplete="off" list="idees-lieux">
        </span>
    </label>
    <datalist id="idees-lieux">
        {{ $slot }}
    </datalist>
    <button class="bouton {{ $accueil ? 'accent' : '' }}" type="submit">{{ $accueil ? 'Chercher' : 'Rechercher' }} <x-public.icone nom="fleche"/></button>
</div>
