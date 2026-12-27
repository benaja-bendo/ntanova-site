@use('App\Support\Demandes\Place')
@use('App\Enums\Role')
<x-mise-en-page titre="Équipe NTanova" :retour="Place::versATraiter()">
    <p class="indication">Qui entre dans l’administration, et pour quoi faire. Tes propres accès se changent par un autre membre de l’équipe.</p>
    <ul class="lignes-relais">
        @foreach ($equipe as $un)
            <li><a href="{{ route('admin.utilisateurs.voir', $un) }}#equipe"><span><strong>{{ $un->name }}{{ $un->id === auth()->id() ? ' (toi)' : '' }}</strong>
                <span class="indication">{{ $un->email }}<br>{{ $un->roles->map(fn ($role) => Role::tryFrom($role->name))->filter(fn ($role) => $role && $role !== Role::Relais)->map(fn ($role) => $role->libelle())->implode(', ') }}</span></span></a></li>
        @endforeach
    </ul>

    <h2>Donner ou retirer une fonction</h2>
    <form method="POST" action="{{ route('admin.roles.modifier') }}" @if (old('email')) id="saisie" data-non-envoye @endif>
        @csrf
        <input type="hidden" name="formulaire" value="equipe">
        <x-ui.champ nom="email" libelle="Adresse e-mail de la personne" aide="Son compte doit exister et son adresse être confirmée." type="email" maxlength="255" autocomplete="off" required :value="old('email')"/>
        @include('admin.roles-choix')
        <x-ui.bouton name="geste" value="attribuer">Donner cette fonction</x-ui.bouton>
        <x-ui.bouton name="geste" value="retirer">Retirer cette fonction</x-ui.bouton>
    </form>
</x-mise-en-page>
