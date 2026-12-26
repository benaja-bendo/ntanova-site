@use('App\Support\Demandes\Place')
{{-- D'abord les fiches qui ressemblent ; la recherche ensuite, pour tout le reste. --}}
@if ($proches && ! $chercheNom)
    <p>{{ count($proches) > 1 ? 'Ces écoles ressemblent' : 'Cette école ressemble' }} {{ $releve ? 'à ce relevé' : 'à ce signalement' }} :</p>
    <div class="lignes-ecoles">
        @foreach ($proches as $proche)
            <x-ui.ligne :href="Place::garder(route('admin.signalements.examiner', [$item, 'site' => $proche['site']->id])).'#decision'">
                <strong>{{ $proche['site']->institution->name }}</strong>
                <span>{{ $proche['site']->nomEtVille() }} · {{ implode(', ', $proche['raisons']) }}</span>
            </x-ui.ligne>
        @endforeach
    </div>
@endif
<form method="get" action="{{ route('admin.signalements.examiner', $item) }}#decision">
    @foreach (Place::portee(request())?->valeurs() ?? [] as $nom => $valeur)
        <input type="hidden" name="{{ Place::CHAMP }}[{{ $nom }}]" value="{{ $valeur }}">
    @endforeach
    <label for="recherche">{{ $proches && ! $chercheNom ? 'Ou cherche un autre nom' : 'Nom ou partie du nom' }}</label>
    <input id="recherche" type="search" name="nom" maxlength="200" value="{{ $recherche }}">
    <x-ui.bouton second>Chercher</x-ui.bouton>
</form>
@if (! $proches || $chercheNom)
    @forelse ($ecoles as $trouvee)
        <h3>{{ $trouvee->name }}</h3>
        @foreach ($trouvee->campuses as $lieu)
            <p>
                {{ $lieu->displayName() }}@if ($lieu->label || ! $lieu->city) · {{ $lieu->city ?? 'Ville à vérifier' }} {{ $lieu->district }}@endif @if ($lieu->public_number) · nº {{ $lieu->public_number }}@endif · {{ $lieu->publication->libelle() }}<br>
                <a class="lien-compte" href="{{ Place::garder(route('admin.signalements.examiner', [$item, 'site' => $lieu->id])) }}#decision">C’est cette école : comparer</a>
            </p>
        @endforeach
        <p><a class="lien-compte" href="{{ Place::garder(route('admin.signalements.examiner', [$item, 'ecole' => $trouvee->id])) }}#decision">C’est un autre lieu de cette école</a></p>
    @empty
        <x-ui.vide>Aucun nom trouvé. Essaie un autre mot avant de créer une école.</x-ui.vide>
    @endforelse
    {{ $ecoles->fragment('decision')->links('admin.pages') }}
@endif
