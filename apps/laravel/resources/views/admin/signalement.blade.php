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
            <a class="action" href="#decision">{{ $titreDecision }}</a>
            <a class="action-secondaire" href="{{ $proches ? '#proches' : '#deja' }}">{{ $proches ? 'Comparer avec les écoles qui ressemblent' : 'Chercher si l’école existe déjà' }}</a>
        </p>
    @elseif ($item->campus)
        <p class="ma-page-barre">
            @if ($item->campus->publication === Publication::Brouillon)
                <a class="action" href="{{ route('admin.catalogue.publier.voir', $item->campus) }}">Ouvrir le brouillon</a>
            @elseif ($item->campus->publication === Publication::Publiee && $item->campus->public_number)
                <a class="action" href="{{ $item->campus->adressePublique() }}/">Voir la page publique</a>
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
        <section class="dossier" id="deja" aria-labelledby="titre-deja">
            <h2 id="titre-deja" class="mt-0">Déjà sur NTanova ?</h2>
            <form method="get" action="{{ route('admin.signalements.examiner', $item) }}#deja">
                <label for="recherche">Nom ou partie du nom</label>
                <input id="recherche" name="nom" maxlength="200" value="{{ $recherche }}">
                <button class="secondaire">Rechercher</button>
            </form>
            @if ($proches && ! $chercheNom)
                <p>{{ Enseignement::nombre(count($proches), 'fiche ressemble', 'fiches ressemblent') }} {{ $releve ? 'à ce relevé' : 'à cette école' }}. <a href="#proches">Comparez avant de créer</a>, ou cherchez un autre nom.</p>
            @else
            @forelse ($ecoles as $trouvee)
                <h3>{{ $trouvee->name }}</h3>
                @foreach ($trouvee->campuses as $lieu)
                    <p>
                        {{ $lieu->displayName() }}@if ($lieu->label || ! $lieu->city) · {{ $lieu->city ?? 'Ville à vérifier' }} {{ $lieu->district }}@endif @if ($lieu->public_number) · nº {{ $lieu->public_number }}@endif · [{{ $lieu->publication->libelle() }}]<br>
                        <a class="lien-compte" href="{{ route('admin.signalements.examiner', [$item, 'site' => $lieu->id]) }}#decision">C’est cette école : comparer</a>
                    </p>
                @endforeach
                <p><a class="lien-compte" href="{{ route('admin.signalements.examiner', [$item, 'ecole' => $trouvee->id]) }}#decision">C’est un autre site de cet établissement</a></p>
            @empty
                <p>Aucun nom trouvé. Essayez un autre mot avant de créer une école.</p>
            @endforelse
            {{ $ecoles->fragment('deja')->links() }}
            @endif
        </section>

        <section class="dossier" id="decision" aria-labelledby="titre-decision">
            <h2 id="titre-decision" class="mt-0">{{ $titreDecision }}</h2>
            @if ($site || $ecole)
                <p><a class="lien-compte" href="{{ route('admin.signalements.examiner', [$item, 'creer' => 1]) }}#decision">Créer plutôt une nouvelle école</a></p>
            @endif
            @if ($site)
                @include('admin.signalement.rapprocher')
            @else
                @include('admin.signalement.creer')
            @endif
        </section>

        @php($reponse = in_array(old('geste'), ['preciser', 'examen', 'refuser'], true))
        <details class="dossier" @if ($reponse) open @endif>
            <summary>Répondre sans accepter</summary>
            <form method="post" action="{{ route('admin.signalements.decider', $item) }}">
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
