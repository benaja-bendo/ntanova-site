@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Enums\Publication')
@use('App\Support\AdressesEcole')
@use('App\Support\Demandes\Place')
@use('App\Support\Enseignement')
@php
    // Sans compte d'école, le fondateur publie lui-même ; avec un compte, l'école confirme ce qu'il prépare. Sinon NTanova pose une question.
    $desaccord = DesaccordOuvert::sur($site);
    $direct = $mandat || $seul || $ecoleConfirme;
    $garder = fn (string $adresse): string => $mandat ? $adresse : Place::garder($adresse);
    $lienPreparer = fn (string $op, mixed $formation = null, ?string $groupe = null): string => $garder(AdressesEcole::formationsPreparer($site, $op, $formation, $groupe, $mandat));
@endphp
<x-mise-en-page :mandat="$mandat" titre="Formations et groupes de cours" :ecole="$mandat ? $site->institution : null"
    :retour="$mandat ? ['adresse' => AdressesEcole::maPage($site, $mandat), 'libelle' => 'Page publique'] : Place::retour(route('admin.catalogue.site', $site), 'Dossier de l’école')">
    @if ($mandat)
        <x-contexte :mandat="$mandat" :site="$site"/>
    @else
        <p class="contexte"><strong>{{ $site->institution->name }}</strong> · @include('formations.lieu')</p>
    @endif
    <nav aria-label="Autour des formations">
        @if ($site->publication === Publication::Publiee && $site->public_number)<a href="{{ $site->adressePublique() }}/">Voir la page publique</a>@endif
        <a href="#suivi">{{ $mandat ? 'Vos demandes' : 'Suivi des propositions' }}</a>
        @unless ($mandat)
            @if (($venue = Place::portee(request())) && $venue->dossier === null)<a href="{{ Place::garder(route('admin.catalogue.site', $site)) }}">Dossier de l’école</a>@endif
            <a href="{{ route('admin.formations.index') }}">Toutes les propositions</a>
        @endunless
    </nav>
    @if ($desaccord && ! $mandat)
        <x-ui.message><x-raison :phrase="DesaccordOuvert::MOTIF" :ecole="$site->institution_id"/></x-ui.message>
    @elseif ($seul)
        <p>Cette école n’a pas de compte : tu publies toi-même, en notant d’où vient le renseignement.</p>
    @elseif ($ecoleConfirme)
        <p>Cette école a un compte : tu prépares, elle confirme, puis tu publies.</p>
    @elseif (! $mandat)
        @if ($blocage && ! $errors->has('representation'))
            <x-ui.message><x-raison :phrase="$blocage" :ecole="$site->institution_id"/></x-ui.message>
        @endif
        @if ($aPublier)
            <x-ui.message>Cette page n’est pas encore en ligne. <a href="{{ $garder(route('admin.catalogue.publier.voir', $site)) }}">Publie-la d’abord</a>, puis ajoute ses formations.</x-ui.message>
        @endif
        <p>Choisis ce qui manque ou ce qui a changé. La demande restera dans ton espace jusqu’à ce que tu aies contacté l’établissement.</p>
    @endif
    @if ($cycles)
        <x-ui.ligne href="{{ $lienPreparer('creer') }}">
            <strong>{{ $direct ? 'Ajouter une formation' : 'Demander une formation manquante' }}</strong>
            <span>Sur ce site uniquement</span>
        </x-ui.ligne>
    @else
        <x-ui.message>Les niveaux proposés sur ce site restent à confirmer avant l’ajout d’une formation.</x-ui.message>
    @endif
    <h2>Catalogue actuel</h2>
    @forelse ($formations as $formation)
        <article class="dossier">
            <h3 class="mt-0">{{ $formation->title }}</h3>
            <p>{{ implode(' · ',[Enseignement::CYCLES[$formation->cycle], ...Enseignement::details($formation)]) }}</p>
            <p><a class="lien-compte" href="{{ $lienPreparer('corriger', $formation) }}">{{ $direct ? 'Corriger la formation' : 'Faire préciser la formation' }}</a></p>
            @foreach ($formation->sessions as $groupe)
                <section>
                    <h4>{{ $groupe['title'] }}</h4>
                    @include('formations.seance')
                    <p><a class="lien-compte" href="{{ $lienPreparer('modifier_groupe', $formation, $groupe['code']) }}">{{ $direct ? 'Modifier le groupe' : 'Faire préciser les séances' }}</a></p>
                    <p><a class="lien-compte" href="{{ $lienPreparer('retirer_groupe', $formation, $groupe['code']) }}">{{ $direct ? 'Retirer le groupe' : 'Vérifier le retrait du groupe' }}</a></p>
                </section>
            @endforeach
            <p><a class="lien-compte" href="{{ $lienPreparer('ajouter_groupe', $formation) }}">{{ $direct ? 'Ajouter un groupe' : 'Demander les horaires d’un groupe' }}</a></p>
            <details>
                <summary>Autres actions</summary>
                @if ($site->public_number)<p><a class="lien-compte" href="{{ $site->adressePublique() }}/?formation={{ $formation->public_code }}">Ouvrir cette formation sur la page publique</a></p>@endif
                <p><a class="lien-compte" href="{{ $lienPreparer('retirer', $formation) }}">{{ $direct ? 'Retirer la formation' : 'Vérifier le retrait de cette formation' }}</a></p>
            </details>
        </article>
    @empty
        <x-ui.vide>Aucune formation affichée sur ce site pour le moment.</x-ui.vide>
    @endforelse
    {{ $formations->links() }}
    <h2 id="suivi">{{ $mandat ? 'Vos demandes' : 'Suivi des propositions' }}</h2>
    @forelse ($propositions as $item)
        @include('formations.suivi')
    @empty
        <x-ui.vide>{{ $mandat ? 'Aucune demande pour le moment.' : 'Aucune proposition pour le moment.' }}</x-ui.vide>
    @endforelse
    {{ $propositions->fragment('suivi')->links() }}
    @if ($mandat)
        <a class="lien-compte" href="{{ AdressesEcole::espace($mandat, $site) }}">Mon espace école</a>
    @endif
</x-mise-en-page>
