<x-mise-en-page titre="Devenir relais">
    <p>Recensez les écoles au Congo-Brazzaville. NTanova vérifie chaque relevé avant publication.</p>
    @if ($actif)
        <x-ui.ligne href="{{ route('relais') }}">Espace relais</x-ui.ligne>
    @else
        @if ($demande)
            <x-ui.bloc>
                <h2>{{ \App\Models\RelayApplication::ETATS[$demande->status] }}</h2>
                @if ($demande->answer)<p>{{ $demande->answer }}</p>@endif
                @if ($demande->status === 'attente')
                    <p>NTanova doit examiner votre demande.</p>
                    <form method="post" action="{{ route('candidature.retirer',$demande) }}">
                        @csrf
                        <input type="hidden" name="revision" value="{{ $demande->revision }}">
                        <button class="secondaire">Retirer ma candidature</button>
                    </form>
                @elseif ($demande->status === 'suspendue')
                    <p>NTanova doit réexaminer votre accès avant que vous puissiez reprendre les relevés.</p>
                @endif
            </x-ui.bloc>
        @endif
        @unless (in_array($demande?->status,['attente','suspendue'],true))
            <form method="post" action="{{ route('candidature.demander') }}">
                @csrf
                <p>Vous gardez vos autres accès, quelle que soit la réponse.</p>
                <x-ui.confirmation name="accord">Je souhaite transmettre ma candidature à NTanova avec mon nom et l’adresse confirmée de mon compte.</x-ui.confirmation>
                <button>Présenter ma candidature</button>
            </form>
        @endunless
    @endif
</x-mise-en-page>
