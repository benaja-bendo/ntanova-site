<x-mise-en-page titre="Mes espaces">
    @forelse ($ecoles as $ecole)
        <h2>{{ $ecole->name }}</h2>
        <div class="places">
            @foreach ($fonctions->get($ecole->id) as $fonction)
                <x-ui.place :href="$fonction['url']" :nom="$fonction['nom']" :detail="$fonction['detail']" icone="ecole"/>
            @endforeach
        </div>
        @foreach ($ecole->campuses as $site)
            <p><a class="lien-compte" href="{{ $site->adressePublique() }}/">Voir la page publique · {{ $site->label ?: $site->city }} (nº {{ $site->public_number }})</a></p>
        @endforeach
    @empty
        <h2>Mes écoles</h2>
        @if ($fermees->isEmpty())
            <x-ui.vide>Aucun accès actif. Vous pouvez accepter une invitation adressée à votre compte.</x-ui.vide>
            <p><a class="lien-compte" href="{{ route('mon-compte') }}#invitations">Voir mes invitations</a></p>
        @endif
    @endforelse
    <x-ecoles-fermees :sites="$fermees"/>
    @if ($administration || $relais)
        <h2>NTanova</h2>
        <div class="places">
            @if ($administration)<x-ui.place :href="route('admin')" nom="Administration" icone="liste"/>@endif
            @if ($relais)<x-ui.place :href="route('relais')" nom="Espace relais" icone="carte"/>@endif
        </div>
    @endif
    <h2>Et aussi</h2>
    <div class="places">
        <x-ui.place :href="route('acces.index')" nom="Mes accès et mes départs" detail="En cours, à venir ou en pause"/>
    </div>
</x-mise-en-page>
