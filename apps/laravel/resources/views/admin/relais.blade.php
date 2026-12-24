@use('App\Support\Demandes\Place')
<x-mise-en-page titre="Candidatures des relais">
    <x-ui.vers-a-traiter/>
    @forelse ($demandes as $demande)
        <article @class(['dossier', 'dossier-vise' => $demande->id === $visee])>
            <h2>{{ $demande->user->name }}</h2>
            <p>{{ $demande->user->email }} · {{ \App\Models\RelayApplication::ETATS[$demande->status] }}</p>
            @if ($demande->answer)<p>{{ $demande->answer }}</p>@endif
            @if ($demande->user_id === auth()->id())
                <p>Une autre personne doit décider.</p>
            @else
                <form method="post" action="{{ Place::garder(route('admin.relais.traiter',$demande)) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $demande->revision }}">
                    <label>Réponse au candidat, obligatoire pour refuser ou suspendre
                        <textarea name="message" maxlength="300"></textarea>
                    </label>
                    @switch($demande->status)
                        @case('attente')
                            <button name="geste" value="accepter">Accepter la candidature</button>
                            <button name="geste" value="refuser" class="secondaire">Refuser</button>
                            @break
                        @case('acceptee')
                            <button name="geste" value="suspendre" class="secondaire">Suspendre la collecte</button>
                            @break
                        @case('suspendue')
                            <button name="geste" value="retablir">Rétablir la collecte</button>
                    @endswitch
                </form>
            @endif
        </article>
    @empty
        <x-ui.vide>Aucune candidature à examiner.</x-ui.vide>
    @endforelse
    {{ $demandes->links() }}
    @if ($existants->isNotEmpty())
        <h2>Relais déjà en activité sans candidature</h2>
        @foreach ($existants as $compte)
            <article class="dossier">
                <h3>{{ $compte->name }}</h3>
                <p>{{ $compte->email }}</p>
                @if ($compte->id !== auth()->id())
                    <form method="post" action="{{ Place::garder(route('admin.relais.suspendre',$compte)) }}">
                        @csrf
                        <label>Motif communiqué au relais
                            <textarea name="message" maxlength="300" required></textarea>
                        </label>
                        <button class="secondaire">Suspendre la collecte</button>
                    </form>
                @endif
            </article>
        @endforeach
        {{ $existants->links() }}
    @endif
</x-mise-en-page>
