@props(['champ', 'sac' => 'default', 'viser' => false, 'id' => null])
{{-- « viser » : après un refus, la page s'ouvre sur ce message plutôt que tout en haut. --}}
@error($champ, $sac)
    <p class="erreur" role="alert" @if ($id) id="{{ $id }}" @endif @if ($viser) tabindex="-1" autofocus @endif>{{ $message }}</p>
@enderror
