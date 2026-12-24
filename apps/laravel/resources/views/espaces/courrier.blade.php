<x-mise-en-page titre="Courrier de démonstration">
    <p class="indication">Le courrier reste sur ce Mac. Seul le dernier message demandé depuis ce navigateur est visible ici.</p>
    @php($message = session('demonstration.courrier'))
    @if ($message && $message['date'] > now()->subHour()->timestamp)
        <x-ui.bloc>
            <p>Pour <strong>{{ $message['adresse'] }}</strong></p>
            <x-ui.ligne href="{{ $message['lien'] }}">{{ $message['titre'] }}</x-ui.ligne>
        </x-ui.bloc>
    @else
        <p>Aucun message récent dans cette session.</p>
    @endif
</x-mise-en-page>
