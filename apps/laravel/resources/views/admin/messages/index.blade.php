@use('App\Actions\Messages\Formulaire')
@use('App\Actions\Messages\Traiter')
<x-mise-en-page titre="Messages reçus">
    <a class="lien-compte" href="{{ route('admin') }}">Administration</a>
    @foreach($alertes as $alerte)<x-ui.message ton="succes">{{ $alerte }}</x-ui.message>@endforeach
    <form method="get">
        <label for="nature">Type de demande</label>
        <select id="nature" name="nature">
            <option value="">Tous les types</option>
            @foreach(Formulaire::NATURES as $code=>$nom)<option value="{{ $code }}" @selected($nature===$code)>{{ $nom }}</option>@endforeach
        </select>
        <label for="etat">État</label>
        <select id="etat" name="etat">
            @foreach(['a_traiter'=>'À traiter','tous'=>'Tous les états']+Traiter::ETATS as $code=>$nom)<option value="{{ $code }}" @selected($etat===$code)>{{ $nom }}</option>@endforeach
        </select>
        <label for="reference">Référence exacte, tous états confondus</label>
        <input id="reference" name="reference" maxlength="11" value="{{ $reference }}">
        <button>Rechercher</button>
    </form>
    <h2>{{ $messages->total() }} demande(s)</h2>
    @forelse($messages as $message)
        <x-ui.ligne href="{{ route('admin.messages.detail',$message) }}">
            <strong>{{ Formulaire::NATURES[$message->kind] }} · {{ $message->id }}</strong>
            <span>{{ $message->received_at->timezone('Africa/Brazzaville')->format('d/m/Y H:i') }} · {{ Traiter::ETATS[$message->state] }}</span>
            @if($message->reply_state==='a_faire')<span>Réponse attendue</span>@endif
            @if($message->notice_error)<span>Alerte à vérifier</span>@endif
        </x-ui.ligne>
    @empty
        <x-ui.vide>Aucune demande pour ces critères.</x-ui.vide>
    @endforelse
    {{ $messages->links() }}
</x-mise-en-page>
