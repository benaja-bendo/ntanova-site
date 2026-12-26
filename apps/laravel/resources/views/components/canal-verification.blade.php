@props(['id', 'choix', 'libelle' => 'Comment as-tu vérifié ?', 'repris' => false])
{{-- Comment une fonction a été vérifiée. La saisie revient quand le formulaire est refusé. --}}
@php($faute = $repris ? $errors->first('canal') : '')
<label for="canal-{{ $id }}">{{ $libelle }}</label>
<select id="canal-{{ $id }}" name="canal" required @if ($faute) aria-invalid="true" aria-describedby="faute-canal-{{ $id }}" autofocus @endif>
    <option value="">Choisir</option>
    @foreach ($choix as $cle => $nom)<option value="{{ $cle }}" @selected($repris && old('canal') === $cle)>{{ $nom }}</option>@endforeach
</select>
@if ($faute)<p class="erreur" role="alert" id="faute-canal-{{ $id }}">{{ $faute }}</p>@endif
