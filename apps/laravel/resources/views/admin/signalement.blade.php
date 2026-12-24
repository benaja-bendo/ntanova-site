@use('App\Support\Demandes\Place')
@use('App\Enums\Publication')
@use('App\Support\Enseignement')
@php
    $ouvert = in_array($item->status, ['soumis', 'precision', 'examen'], true);
    $titreDecision = match (true) {
        $site !== null => 'Comparer avec une fiche existante',
        $ecole !== null => 'Ajouter un site à '.$ecole->name,
        $releve !== null => 'Créer l’école depuis ce relevé',
        default => 'Créer l’école',
    };
@endphp
<x-mise-en-page :titre="$item->school_name">
    <p><a class="lien-compte" href="{{ route('admin.signalements.index') }}">Tous les signalements</a></p>
    <p class="contexte">{{ $item::SOURCES[$item->origin] }} · {{ $item::ETATS[$item->status] }}</p>
    @if ($ouvert)
        <p class="ma-page-barre">
            <x-ui.bouton href="#decision">{{ $titreDecision }}</x-ui.bouton>
            <x-ui.bouton href="{{ $proches ? '#proches' : '#deja' }}" second>{{ $proches ? 'Comparer avec les écoles qui ressemblent' : 'Chercher si l’école existe déjà' }}</x-ui.bouton>
        </p>
    @elseif ($item->campus)
        <p class="ma-page-barre">
            @if ($item->campus->publication === Publication::Brouillon)
                <x-ui.bouton href="{{ route('admin.catalogue.publier.voir', $item->campus) }}">Ouvrir le brouillon</x-ui.bouton>
            @elseif ($item->campus->publication === Publication::Publiee && $item->campus->public_number)
                <x-ui.bouton href="{{ $item->campus->adressePublique() }}/">Voir la page publique</x-ui.bouton>
            @endif
        </p>
    @endif

    @if ($releve)
        @include('admin.observation')
    @else
        <p>{{ $item->city ?? 'Localité à préciser' }} {{ $item->district }} · {{ $item::TYPES[$item->kind] }}</p>
        <p>{{ $item->evidence['precision'] ?? '' }}</p>
    @endif
    @foreach ($item->dialogue as $entree)
        <p><strong>{{ $entree['action'] === 'repondre' ? 'Déclarant' : 'NTanova' }}</strong> · {{ $entree['texte'] }}</p>
    @endforeach

    @if ($ouvert)
        <x-ui.bloc id="deja" aria-labelledby="titre-deja">
            <h2 id="titre-deja" class="mt-0">Déjà sur NTanova ?</h2>
            <form method="get" action="{{ route('admin.signalements.examiner', $item) }}#deja">
                @foreach (Place::portee(request())?->valeurs() ?? [] as $nom => $valeur)
                    <input type="hidden" name="{{ Place::CHAMP }}[{{ $nom }}]" value="{{ $valeur }}">
                @endforeach
                <label for="recherche">Nom ou partie du nom</label>
                <input id="recherche" name="nom" maxlength="200" value="{{ $recherche }}">
                <button class="secondaire">Rechercher</button>
            </form>
            @if ($proches && ! $chercheNom)
                <p>{{ Enseignement::nombre(count($proches), 'fiche ressemble', 'fiches ressemblent') }} {{ $releve ? 'à ce relevé' : 'à cette école' }}. <a href="#proches">Compare avant de créer</a>, ou cherche un autre nom.</p>
            @else
            @forelse ($ecoles as $trouvee)
                <h3>{{ $trouvee->name }}</h3>
                @foreach ($trouvee->campuses as $lieu)
                    <p>
                        {{ $lieu->displayName() }}@if ($lieu->label || ! $lieu->city) · {{ $lieu->city ?? 'Ville à vérifier' }} {{ $lieu->district }}@endif @if ($lieu->public_number) · nº {{ $lieu->public_number }}@endif · [{{ $lieu->publication->libelle() }}]<br>
                        <a class="lien-compte" href="{{ Place::garder(route('admin.signalements.examiner', [$item, 'site' => $lieu->id])) }}#decision">C’est cette école : comparer</a>
                    </p>
                @endforeach
                <p><a class="lien-compte" href="{{ Place::garder(route('admin.signalements.examiner', [$item, 'ecole' => $trouvee->id])) }}#decision">C’est un autre site de cet établissement</a></p>
            @empty
                <x-ui.vide>Aucun nom trouvé. Essaye un autre mot avant de créer une école.</x-ui.vide>
            @endforelse
            {{ $ecoles->fragment('deja')->links() }}
            @endif
        </x-ui.bloc>

        <x-ui.bloc id="decision" aria-labelledby="titre-decision">
            <h2 id="titre-decision" class="mt-0">{{ $titreDecision }}</h2>
            @if ($site || $ecole)
                <p><a class="lien-compte" href="{{ Place::garder(route('admin.signalements.examiner', [$item, 'creer' => 1])) }}#decision">Créer plutôt une nouvelle école</a></p>
            @endif
            @if ($site)
                @include('admin.signalement.rapprocher')
            @else
                @include('admin.signalement.creer')
            @endif
        </x-ui.bloc>

        @php($reponse = in_array(old('geste'), ['preciser', 'examen', 'refuser'], true))
        <details class="dossier" @if ($reponse) open @endif>
            <summary>Répondre sans accepter</summary>
            <form method="post" action="{{ Place::garder(route('admin.signalements.decider', $item)) }}">
                @csrf
                <input type="hidden" name="revision" value="{{ $item->revision }}">
                <label for="reponse">Explication envoyée à la personne</label>
                <textarea id="reponse" name="message" rows="3" maxlength="500" required>{{ $reponse ? old('message') : '' }}</textarea>
                @if ($reponse)<x-erreur champ="message" viser/>@endif

                <button name="geste" value="preciser">Demander une précision</button>
                <button class="secondaire" name="geste" value="examen">Signaler un transfert à examiner</button>
                <button name="geste" value="refuser">Refuser</button>
            </form>
        </details>
    @endif
</x-mise-en-page>
