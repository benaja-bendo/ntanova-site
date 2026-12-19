<x-mise-en-page titre="Courrier de démonstration">
    <p class="indication">Le courrier reste sur ce Mac. Seul le dernier message demandé depuis ce navigateur est visible ici.</p>
    @php($message = session('demonstration.courrier'))
    @if ($message && $message['date'] > now()->subHour()->timestamp)
        <section class="dossier">
            <p>Pour <strong>{{ $message['adresse'] }}</strong></p>
            <a class="choix" href="{{ $message['lien'] }}">{{ $message['titre'] }}</a>
        </section>
    @else
        <p>Aucun message récent dans cette session.</p>
    @endif
</x-mise-en-page>
