@use('App\Support\Demandes\Place')
@use('App\Actions\Messages\MotsDesMessages')
@use('App\Actions\Messages\Traiter')
@use('App\Support\Enseignement')
<x-mise-en-page titre="Messages" :retour="Place::versATraiter()">
    @php($garde = array_filter(['etat' => $etat === 'a_traiter' ? null : $etat]))
    <x-ui.filtres :choix="MotsDesMessages::FILTRES" :nombres="$nombres" :actif="$reference !== '' ? '' : ($nature ?: null)" nom="Filtrer les messages"
        :adresses="['tout' => route('admin.messages.index', $garde)] + array_map(fn (string $cle): string => route('admin.messages.index', ['nature' => $cle] + $garde), array_combine(array_keys(MotsDesMessages::FILTRES), array_keys(MotsDesMessages::FILTRES)))"/>
    <h2>@if ($reference !== '')Le message cherché @elseif ($etat === 'a_traiter')À traiter @elseif ($etat === 'close')Classés @elseif ($etat === 'indesirable')Indésirables @else Tous les messages @endif</h2>
    <ul class="liste-messages">
        @forelse ($messages as $message)
            @php($ecole = $message->campus)
            <li>
                <a href="{{ route('admin.messages.detail', $message) }}"><strong>{{ MotsDesMessages::titre($message->kind, $message->decision) }}</strong></a>
                @if ($message->closed_at === null && $message->kind === 'retrait' && ! $message->decision)<x-ui.etat ton="urgent">Urgent</x-ui.etat>@endif
                @if ($message->state !== 'recue')<x-ui.etat :ton="$message->state === 'close' ? 'publie' : 'attente'">{{ Traiter::reste($message) ?? Traiter::ETATS[$message->state] }}</x-ui.etat>@endif
                @if ($ecole)<p><a class="lien-compte" href="{{ route('admin.catalogue.site', $ecole) }}">{{ implode(' · ', array_filter([$ecole->institution?->name, $ecole->label, $ecole->city])) }}</a></p>@endif
                <p class="indication">Reçu le {{ Enseignement::date($message->received_at) }}@if ($message->reply_state === 'a_faire') · Une réponse est attendue @endif @if ($message->notice_error && ! $message->notified_at) · Aucun e-mail ne l’a annoncé @endif<br>Référence {{ $message->id }}</p>
            </li>
        @empty
            <li><x-ui.vide>{{ $reference !== '' ? 'Aucun message ne porte cette référence.' : ($etat === 'a_traiter' ? 'Aucun message à traiter ici.' : 'Aucun message ici.') }}</x-ui.vide></li>
        @endforelse
    </ul>
    {{ $messages->links() }}
    @foreach ($alertes as $alerte)<x-ui.message>{{ $alerte }}</x-ui.message>@endforeach
    <details class="detail-fiche" @if ($reference !== '') open @endif>
        <summary>Retrouver un message</summary>
        <p>
            @foreach (['a_traiter' => 'À traiter', 'close' => 'Classés', 'indesirable' => 'Indésirables', 'tous' => 'Tous'] as $code => $nom)
                <a class="lien-compte" href="{{ route('admin.messages.index', array_filter(['etat' => $code === 'a_traiter' ? null : $code, 'nature' => $nature])) }}" @if ($reference === '' && $etat === $code) aria-current="true" @endif>{{ $nom }}</a>
            @endforeach
        </p>
        <form method="get">
            <x-ui.champ nom="reference" libelle="Référence du message" aide="Celle que la personne a reçue, par exemple C-7KQ2-M9XA." maxlength="20" autocomplete="off" value="{{ $reference }}"/>
            <x-ui.bouton second>Chercher</x-ui.bouton>
        </form>
    </details>
</x-mise-en-page>
