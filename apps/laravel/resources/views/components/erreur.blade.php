@props(['champ', 'sac' => 'default'])
@error($champ, $sac)
    <p class="erreur" role="alert">{{ $message }}</p>
@enderror
