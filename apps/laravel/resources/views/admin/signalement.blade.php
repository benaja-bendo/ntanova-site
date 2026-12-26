@use('App\Actions\Ecoles\LireReleve')
@use('App\Support\Demandes\Place')
@use('App\Enums\Publication')
@use('App\Support\Enseignement')
@php($ouvert = in_array($item->status, ['soumis', 'precision', 'examen'], true))
<x-mise-en-page :titre="$item->school_name" :retour="Place::portee(request()) ? null : ['adresse' => route('admin.signalements.index'), 'libelle' => 'Relevés et signalements']">
    @include('admin.signalement.suite')
    <p class="contexte">{{ $releve && $releve['pris_le'] ? LireReleve::VISITES[$releve['visite_type']].' du '.Enseignement::date($releve['pris_le']) : $item::SOURCES[$item->origin] }} · {{ $item::ETATS[$item->status] }}</p>
    @if (! $ouvert && $item->campus)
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
        @if (filled($item->evidence['precision'] ?? null))<p>{{ $item->evidence['precision'] }}</p>@endif
        @include('admin.signalement.decision')
    @endif
    {{-- Ouvert depuis « À traiter », c'est cette liste qui mène à la suivante. --}}
    @if ($file)
        <nav class="suivant-releve" aria-label="Relevés à examiner">
            @if ($file['rang'])<p class="indication">{{ $file['rang'] }} sur {{ $file['total'] }} à examiner</p>@endif
            @if ($file['suivant'])
                <x-ui.bouton href="{{ route('admin.signalements.examiner', $file['suivant']) }}" second>Passer au suivant</x-ui.bouton>
            @else
                <p><strong>{{ $file['total'] > 1 ? 'C’est le dernier de la liste.' : 'Il n’y en a pas d’autre à examiner.' }}</strong> <a class="lien-compte" href="{{ route('admin.signalements.index') }}">{{ $file['total'] > 1 ? 'Revoir ceux que tu as passés' : 'Revenir à la liste' }}</a></p>
            @endif
        </nav>
    @endif
    @if ($releve)
        <dialog class="visionneuse" aria-label="Photo du relevé"><form method="dialog"><button class="secondaire">Fermer</button></form><img alt=""></dialog>
        @vite('resources/js/releve.js')
    @endif
</x-mise-en-page>
