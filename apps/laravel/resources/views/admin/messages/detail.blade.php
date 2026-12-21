@use('App\Actions\Messages\Formulaire')
@use('App\Actions\Messages\Traiter')
<x-mise-en-page :titre="Formulaire::NATURES[$message->kind]">
    <a class="lien-compte" href="{{ route('admin.messages.index') }}">Messages reçus</a>
    <h2>{{ $message->id }} · {{ Traiter::ETATS[$message->state] }}</h2>
    <p>Reçu le {{ $message->received_at->timezone('Africa/Brazzaville')->format('d/m/Y à H:i') }} · Heure de Brazzaville</p>
    @if($message->opened_at)
        @if($site)<p>{{ $site->institution?->name }} · {{ $site->label }} · nº {{ $site->public_number }}</p>@endif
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
    <form method="post" action="{{ route('admin.messages.agir',$message) }}">
        @csrf
        <input type="hidden" name="version" value="{{ $message->row_version }}">
        @include('admin.messages.actions')
    </form>
</x-mise-en-page>
