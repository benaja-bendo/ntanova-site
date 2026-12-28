@props(['criteres'=>null])
{{-- Les deux champs de la recherche, les mêmes sur l’accueil, dans l’annuaire et sur une page introuvable. Emplacement : des lieux à proposer. --}}
<div class="capsule">
    <label for="q">École, niveau ou formation
        <span class="champ-icone">
            <x-public.icone nom="recherche"/>
            <input id="q" type="search" name="q" value="{{ $criteres?->valeur('q') }}" placeholder="Primaire, anglais…" maxlength="100" autocomplete="off" list="idees">
        </span>
    </label>
    <datalist id="idees">
        @foreach(['Maternelle','Primaire','Collège','Lycée','Anglais','Cours du soir','Informatique','Menuiserie','Gestion'] as $idee)<option value="{{ $idee }}"></option>@endforeach
    </datalist>
    <label for="ou">Ville ou quartier
        <span class="champ-icone">
            <x-public.icone nom="lieu"/>
            <input id="ou" type="search" name="ou" value="{{ $criteres?->valeur('ou') }}" placeholder="Ex. Tié-Tié" maxlength="120" autocomplete="off" list="idees-lieux">
        </span>
    </label>
    <datalist id="idees-lieux">
        {{ $slot }}
    </datalist>
    <button class="bouton accent" type="submit">Chercher <x-public.icone nom="fleche"/></button>
</div>
{{-- Les pictogrammes que le script pose devant chaque suggestion, selon sa nature. --}}
@foreach(['Niveau' => 'livre', 'Formation' => 'ecole', 'École' => 'batiment', 'Ville' => 'lieu', 'Arrondissement' => 'lieu', 'Quartier' => 'lieu', 'suite' => 'chevron'] as $nature => $picto)
    <template data-picto="{{ $nature }}"><x-public.icone :nom="$picto"/></template>
@endforeach
