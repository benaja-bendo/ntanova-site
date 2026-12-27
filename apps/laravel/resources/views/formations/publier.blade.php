@use('App\Support\Demandes\Place')
@use('App\Models\CampusPublicationProposal')
@use('App\Models\ProgramProposal')
@use('App\Support\Enseignement')
{{-- NTanova saisit avec sa source et relit la page telle qu'elle sera. Sans compte d'école, le fondateur publie ; sinon, l'école confirme d'abord. --}}
@php($haut = Place::retour($retour, 'Formations et groupes de cours'))
<x-mise-en-page :titre="ProgramProposal::OPERATIONS[$operation]" :retour="$haut">
    @unless ($haut)<a class="lien-compte" href="{{ $retour }}">Formations et groupes de cours</a>@endunless
    <p class="contexte"><strong>{{ $site->institution->name }}</strong> · @include('formations.lieu')</p>
    @if ($formation)
        <p><strong>{{ $formation->title }}</strong>@if ($session) · {{ $session['title'] }}@endif</p>
    @endif
    @if ($ecoleConfirme && ! in_array($operation, ['retirer', 'retirer_groupe'], true))<x-avant-correction :site="$site" attend/>@endif
    @if ($demande)
        <p>Réponse de l’école, le {{ Enseignement::date($demande->evidence['recu']) }} :<br>{{ $demande->evidence['reponse'] }}</p>
    @endif
    @if ($apercu)
        <x-ui.bloc aria-labelledby="titre-apercu">
            <h2 id="titre-apercu" class="mt-0">Ce que verront les familles</h2>
            @if ($operation === 'retirer')
                <x-ui.message>« {{ $formation->title }} » ne figurera plus sur la page, ni ses groupes, ni ses tarifs.</x-ui.message>
            @else
                @if ($operation === 'retirer_groupe')
                    <x-ui.message>Le groupe « {{ $session['title'] }} » ne figurera plus sur la page. La formation reste visible.</x-ui.message>
                @endif
                <div class="apercu-cours">
                    <p class="domaine">{{ $offre->domain_name ?: Enseignement::CYCLES[$offre->cycle] }}</p>
                    @include('fiche.formation', ['formation' => $offre, 'selectionnee' => false, 'sansLien' => true, 'cheminPage' => ''])
                </div>
                @foreach ($proches as $proche)
                    <x-ui.message><strong>Même nom, même niveau.</strong> « {{ implode(' · ', [$proche->title, ...Enseignement::details($proche)]) }} » est déjà sur la page. Si c’est la même, <a href="{{ route('admin.formations.preparer', [$site, 'corriger', $proche]) }}">corrige-la</a> au lieu {{ $ecoleConfirme ? 'd’envoyer' : 'de publier' }} celle-ci.</x-ui.message>
                @endforeach
            @endif
            @if ($comparaison)
                <h3>Ce qui change</h3>
                <x-comparaison :comparaison="$comparaison" :niveau="3"/>
            @endif
            <p class="indication">Gardé en privé : {{ CampusPublicationProposal::ORIGINES[$apercu['provenance']['source_origin']] }}, le {{ Enseignement::date($apercu['provenance']['source_date']) }} · {{ $apercu['provenance']['source_reference'] }}</p>
            @if ($ecoleConfirme)
                <p>Cette école a un compte : elle lira ce changement dans son espace. Rien ne paraît avant qu’elle confirme.</p>
            @endif
            <form method="post" action="{{ Place::garder(route($ecoleConfirme ? 'admin.formations.envoyer-ecole' : 'admin.formations.publier-fondateur', $site)) }}">
                @csrf
                <input type="hidden" name="preuve" value="{{ $apercu['preuve'] }}">
                @if ($ecoleConfirme)
                    <button>Envoyer à l’école</button>
                @elseif (in_array($operation, ['retirer', 'retirer_groupe'], true))
                    <button value="retirer">Retirer de la page</button>
                @else
                    <x-avant-correction :site="$site"/>
                    <button>Publier</button>
                @endif
            </form>
        </x-ui.bloc>
        <details class="dossier">
            <summary>Corriger ma saisie</summary>
            @include('formations.saisir')
        </details>
    @else
        <x-ui.bloc>
            @include('formations.saisir')
        </x-ui.bloc>
        @unless ($demande)
            <p><a class="lien-compte" href="{{ Place::garder(request()->url().'?question=1') }}">Il manque ce renseignement ? Préparer une question pour l’école</a></p>
        @endunless
    @endif
</x-mise-en-page>
