<x-mise-en-page titre="Accès de l’équipe NTanova">
    <p>La personne doit avoir confirmé son adresse. Seul un autre membre de l’équipe peut modifier vos accès.</p>
    <form method="POST" action="{{ route('admin.roles.modifier') }}">
        @csrf
        <label for="email">Adresse du compte</label>
        <input type="email" name="email" id="email" required>
        <x-erreur champ="email" />
        <label for="role">Fonction</label>
        <select id="role" name="role">
            @foreach ($roles as $role)
                <option value="{{ $role->value }}">{{ ['relecteur'=>'Relecture', 'decideur'=>'Décision et relecture', 'publication'=>'Publication', 'assistance'=>'Assistance'][$role->value] }}</option>
            @endforeach
        </select>
        <x-erreur champ="role" />
        <button name="geste" value="attribuer">Attribuer</button>
        <button name="geste" value="retirer">Retirer</button>
    </form>
    <p><a href="{{ route('admin') }}">Retour à l’administration</a></p>
</x-mise-en-page>
