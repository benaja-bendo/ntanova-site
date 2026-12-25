@use('App\Support\Demandes\Place')
@use('App\Actions\Messages\Formulaire')
@use('App\Actions\Messages\Traiter')
<x-mise-en-page :titre="Formulaire::NATURES[$message->kind]">
    <a class="lien-compte" href="{{ route('admin.messages.index') }}">Messages reçus</a>
    <h2>{{ $message->id }} · {{ Traiter::ETATS[$message->state] }}</h2>
    <p>Reçu le {{ $message->received_at->timezone('Africa/Brazzaville')->format('d/m/Y à H:i') }} · Heure de Brazzaville</p>
    @if($message->opened_at)
        @if($site)<p>École : <a href="{{ route('admin.catalogue.site', $site) }}">{{ implode(' · ', array_filter([$site->institution?->name, $site->label, $site->city])) }}</a> · {{ $site->public_number ? 'nº '.$site->public_number : $site->publication->libelle() }}</p>@endif
        @if($enLigne)
            <p>En ligne aujourd’hui, à voir ou à retirer :
                @foreach($enLigne as $rubrique)
                    @unless($loop->first) et @endunless
                    <a href="{{ Place::garder(route('admin.accords.site', [$site, $rubrique])) }}">{{ $rubrique === \App\Enums\RubriquePublique::Frais ? 'ses prix' : 'son numéro' }}</a>
                @endforeach
            </p>
        @endif
        @foreach(['redirected_from'=>'Demande initiale','redirected_to'=>'Demande transmise'] as $cle=>$libelle)
            @if(!empty($message->handling[$cle]))<a href="{{ route('admin.messages.detail',$message->handling[$cle]) }}">{{ $libelle }}</a>@endif
        @endforeach
        @foreach(collect($message->versions)->sortKeysDesc() as $revision=>$version)
            @include('admin.messages.version')
        @endforeach
        @if($message->decision)
            <p>Décision · {{ Traiter::LIBELLES[$message->decision] ?? Traiter::DECISIONS[$message->kind][$message->decision] ?? $message->decision }}</p>
            @if(!empty($message->handling['decision_note']))<p>{{ $message->handling['decision_note'] }}</p>@endif
        @endif
        <p>{{ ['non_demandee'=>'Aucune réponse demandée','a_faire'=>'Réponse attendue','faite'=>'Réponse donnée','impossible'=>'Réponse impossible'][$message->reply_state] }} {{ $message->replied_on?->format('d/m/Y') }}</p>
    @else
        <p>Ouvrir cette demande fige la version à traiter. Les modifications ultérieures seront reçues séparément.</p>
    @endif
    @if($attendEcole)
        <form method="post" action="{{ Place::garder(route('admin.messages.ecole', $message)) }}" class="dossier">
            @csrf
            <input type="hidden" name="version" value="{{ $message->row_version }}">
            @if($proches)
                @include('admin.ecoles-proches', ['ecole' => null, 'corriger' => true])
                <button>Continuer</button>
            @else
                <p>Aucune fiche connue ne ressemble à cette école. La création s’ouvre déjà remplie : rien ne paraît sans ta relecture.</p>
                <button>Créer cette école</button>
            @endif
        </form>
    @endif
    <form method="post" action="{{ Place::garder(route('admin.messages.agir',$message)) }}">
        @csrf
        <input type="hidden" name="version" value="{{ $message->row_version }}">
        @include('admin.messages.actions')
    </form>
</x-mise-en-page>
