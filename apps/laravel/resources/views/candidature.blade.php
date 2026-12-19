<x-mise-en-page titre="Devenir relais">
    <p>Un relais relève des écoles au Congo-Brazzaville. NTanova examine chaque relevé avant toute publication.</p>
    @if ($actif)
        <a class="choix" href="{{ route('relais') }}">Espace relais</a>
    @else
        @if ($demande)
            <section class="dossier">
                <h2>{{ \App\Models\RelayApplication::ETATS[$demande->status] }}</h2>
                @if ($demande->answer)<p>{{ $demande->answer }}</p>@endif
                @if ($demande->status === 'attente')
                    <p>NTanova doit encore examiner votre demande. Vous pouvez la retirer ici.</p>
                    <form method="post" action="{{ route('candidature.retirer',$demande) }}">
                        @csrf
                        <input type="hidden" name="revision" value="{{ $demande->revision }}">
                        <button class="secondaire">Retirer ma candidature</button>
                    </form>
                @elseif ($demande->status === 'suspendue')
                    <p>NTanova doit réexaminer votre accès avant que vous puissiez reprendre les relevés.</p>
                @endif
            </section>
        @endif
        @unless (in_array($demande?->status,['attente','suspendue'],true))
            <form method="post" action="{{ route('candidature.demander') }}">
                @csrf
                <p>Vous gardez vos autres accès, quelle que soit la réponse.</p>
                <label><input type="checkbox" name="accord" value="1" required> Je souhaite transmettre ma candidature à NTanova avec mon nom et l’adresse confirmée de mon compte.</label>
                <button>Présenter ma candidature</button>
            </form>
        @endunless
    @endif
</x-mise-en-page>
