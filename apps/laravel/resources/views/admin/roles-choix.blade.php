{{-- Chaque fonction dit ce qu'elle ouvre : on choisit sans connaître les mots de l'équipe. --}}
<fieldset class="choix-fonction">
    <legend>Fonction</legend>
    @foreach ($roles as $role)
        <label><input type="radio" name="role" value="{{ $role->value }}" required @checked(old('role') === $role->value)> <span><strong>{{ $role->libelle() }}</strong> · {{ $role->permet() }}</span></label>
    @endforeach
</fieldset>
<x-erreur champ="role"/>
