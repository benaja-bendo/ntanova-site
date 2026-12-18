<x-layouts.espace titre="Horaires · {{ $page->nom }}">
    <x-slot:entete>
        <form method="post" action="{{ route('deconnexion') }}">
            @csrf
            <button type="submit" class="espace-lien">Se déconnecter</button>
        </form>
    </x-slot:entete>

    <h1>Horaires du site</h1>
    <p><strong>{{ $page->ecole }}</strong> · {{ $page->nom }}</p>
    {{-- Une saisie refusée se dit à côté du champ de réponse ; tout le reste, ici. --}}
    @if ($errors->any() && ! $errors->has('reponse'))
        <p class="espace-erreur" role="alert">{{ $errors->first() }}</p>
    @endif

    <section class="espace-bloc" aria-labelledby="en-vigueur">
        <h2 id="en-vigueur">En vigueur sur la fiche</h2>
        <p>{{ \App\Metier\Acces\Horaire::enClair($page->horaires) }}</p>
        @if ($page->origine() !== null)
            <p class="espace-note">{{ $page->origine() }}.</p>
        @endif
        @if (! $page->publie)
            <p class="espace-note">La fiche de ce site n’est pas encore publiée.</p>
        @endif
    </section>

    @if ($ouverte !== null)
        <section class="espace-bloc espace-proposition" aria-labelledby="proposition">
            <h2 id="proposition">{{ $ouverte->mienne ? 'Votre proposition envoyée' : 'Proposition envoyée par votre établissement' }}</h2>
            <dl class="espace-fiche">
                <dt>Horaires proposés</dt>
                <dd>{{ \App\Metier\Acces\Horaire::enClair($ouverte->propose) }}</dd>
                <dt>Envoyée le</dt>
                <dd>{{ $ouverte->envoyeeLe->court() }}</dd>
                <dt>Où en est-elle</dt>
                <dd>{{ $ouverte->libelleDuStatut() }}</dd>
            </dl>
            @if ($ouverte->suiviDeLEchange() !== null)
                <p><strong>{{ $ouverte->suiviDeLEchange() }}</strong></p>
            @endif
            <p class="espace-note">NTanova relit la proposition avant de changer la fiche. Jusque-là, les horaires en vigueur restent ceux ci-dessus. Une seule correction des horaires de ce site peut attendre à la fois.</p>
            @if ($ouverte->retirable())
                <p class="espace-note">Pour changer les horaires proposés, retirez-la puis envoyez-en une nouvelle.</p>
                <p><a href="{{ route('horaires.retrait', ['site' => $page->site, 'proposition' => $ouverte->id]) }}" class="espace-lien-danger">Retirer ma proposition</a></p>
            @endif
        </section>

        @if ($ouverte->echanges !== [])
            <section class="espace-bloc" aria-labelledby="echanges">
                <h2 id="echanges">Échanges avec NTanova</h2>
                <x-compte.echanges :messages="$ouverte->echanges" />
            </section>
        @endif

        @if ($echange !== null)
            <form method="post" action="{{ route('horaires.repondre', ['site' => $page->site, 'proposition' => $ouverte->id]) }}" class="espace-formulaire espace-reponse">
                @csrf
                <input type="hidden" name="echange" value="{{ $echange }}">
                <label for="reponse">Votre réponse à NTanova</label>
                <textarea id="reponse" name="reponse" rows="5" maxlength="1000" required aria-describedby="reponse-aide{{ $errors->has('reponse') ? ' reponse-erreur' : '' }}" @if ($errors->has('reponse')) aria-invalid="true" @endif>{{ old('reponse') }}</textarea>
                @error('reponse')
                    <p class="espace-erreur" id="reponse-erreur" role="alert">{{ $message }}</p>
                @enderror
                <p class="espace-note" id="reponse-aide">De 3 à 1 000 caractères, au nom de l’école. La proposition reste la même : {{ $ouverte->mienne ? 'pour changer les horaires proposés, retirez-la puis envoyez-en une nouvelle.' : 'seule la personne qui l’a envoyée peut la retirer.' }}</p>
                <button type="submit">Répondre à NTanova</button>
            </form>
        @endif
    @elseif ($envoi === null)
        <p>NTanova a suspendu les nouvelles corrections pour le moment. Réessayez plus tard.</p>
    @else
        <form method="post" action="{{ route('horaires.store', ['site' => $page->site]) }}" class="espace-formulaire">
            @csrf
            <input type="hidden" name="envoi" value="{{ $envoi }}">
            <fieldset class="espace-choix">
                <legend>Horaires proposés</legend>
                @foreach (\App\Metier\Acces\Horaire::cases() as $horaire)
                    <label>
                        <input type="checkbox" name="horaires[]" value="{{ $horaire->value }}" @checked(in_array($horaire->value, (array) old('horaires', []), true))>
                        {{ $horaire->libelle() }}
                    </label>
                @endforeach
            </fieldset>
            <p class="espace-note">Cochez tous les moments où ce site accueille des élèves. NTanova relit votre proposition avant de changer la fiche : les horaires en vigueur restent affichés jusque-là.</p>
            <button type="submit">Envoyer à NTanova</button>
        </form>
    @endif

    @php($anciennes = array_values(array_filter($page->propositions, fn ($p) => ! $p->ouverte())))
    @if ($anciennes !== [])
        <section class="espace-bloc" aria-labelledby="precedentes">
            <h2 id="precedentes">Propositions précédentes</h2>
            <ul class="espace-liste">
                @foreach ($anciennes as $p)
                    <li>
                        {{ $p->envoyeeLe->court() }} : {{ \App\Metier\Acces\Horaire::enClair($p->propose) }} · {{ $p->libelleDuStatut() }}
                        @if ($p->phraseDuRefus() !== null)
                            <p class="espace-motif">NTanova : « {{ $p->phraseDuRefus() }} »</p>
                        @endif
                        @if ($p->questionsEtReponses() !== [])
                            <details class="espace-details">
                                <summary>Échanges avec NTanova ({{ count($p->questionsEtReponses()) }})</summary>
                                <x-compte.echanges :messages="$p->questionsEtReponses()" />
                            </details>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <p><a href="{{ route('horaires') }}">Horaires de vos sites</a></p>
    <p><a href="{{ route('compte.acces') }}">Mes accès</a></p>
</x-layouts.espace>
