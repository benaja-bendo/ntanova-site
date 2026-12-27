@use('App\Actions\Fortify\CourrierLocal')
@use('Illuminate\Support\Carbon')
<x-mise-en-page titre="Courrier de démonstration">
    <p class="indication">Le courrier reste sur ce Mac. Le dernier lien de compte demandé depuis ce navigateur s’affiche en premier.</p>
    @php($message = session('demonstration.courrier'))
    @php($recus = CourrierLocal::pour(auth()->user()))
    @if ($message && $message['date'] > now()->subHour()->timestamp)
        <x-ui.bloc>
            <p>Pour <strong>{{ $message['adresse'] }}</strong></p>
            <x-ui.ligne href="{{ $message['lien'] }}">{{ $message['titre'] }}</x-ui.ligne>
        </x-ui.bloc>
    @endif
    @auth
        <h2>Messages pour {{ auth()->user()->email }}</h2>
        @forelse ($recus as $recu)
            <article class="dossier">
                <h3>{{ $recu['objet'] }}</h3>
                <p class="indication">{{ Carbon::createFromTimestamp($recu['date'], 'Africa/Brazzaville')->locale('fr')->isoFormat('D MMMM, HH:mm') }}</p>
                @foreach ($recu['texte'] as $ligne)<p class="texte-courrier">{{ $ligne }}</p>@endforeach
                @if ($recu['lien'])<x-ui.ligne href="{{ $recu['lien'] }}">Ouvrir le lien du message</x-ui.ligne>@endif
            </article>
        @empty
            <p>{{ auth()->user()->hasVerifiedEmail() ? 'Aucun message depuis hier.' : 'Confirme d’abord cette adresse pour lire ses messages.' }}</p>
        @endforelse
    @else
        <p>Connecte-toi pour lire les autres messages envoyés à ton adresse.</p>
    @endauth
</x-mise-en-page>
