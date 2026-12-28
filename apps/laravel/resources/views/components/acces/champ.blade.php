@props(['nom', 'libelle', 'type' => 'text', 'valeur' => null, 'faute' => null])
@php($erreurs = $errors->has($faute ?? $nom))
<label for="{{ $nom }}">{{ $libelle }}</label>
<input id="{{ $nom }}" type="{{ $type }}" name="{{ $nom }}" @if($valeur !== null) value="{{ $valeur }}" @endif
    @if($erreurs) aria-invalid="true" aria-describedby="erreur-{{ $nom }}" @endif {{ $attributes->merge(['required' => true]) }}>
<x-erreur :champ="$faute ?? $nom" :id="'erreur-'.$nom"/>
