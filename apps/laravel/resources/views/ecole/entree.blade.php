<x-mise-en-page :titre="$ecoles->isEmpty() ? 'Mon école' : 'Choisir une école'">
    <p class="identite-personne">Compte personnel · <strong>{{ auth()->user()->name }}</strong></p>
    @forelse($ecoles as $ecole)
        <a class="choix choix-ecole" href="{{ route('ecole.choisir',$ecole) }}">
            <x-rond-ecole :ecole="$ecole"/>
            <div>
                <strong>{{ $ecole->name }}</strong>
                @foreach($fonctions->get($ecole->id) as $fonction)
                    <span>{{ $fonction['nom'] }} · {{ $fonction['detail'] }}</span>
                @endforeach
            </div>
        </a>
    @empty
        <section class="dossier">
            <h2>Aucun accès actif</h2>
            <p>Les invitations et le suivi de vos demandes se trouvent dans votre compte personnel.</p>
            <a class="action" href="{{ route('mon-compte') }}#invitations">Voir mes invitations</a>
        </section>
        @if(\App\Support\ServicesScolaires::actif())
            <p><a class="lien-compte" href="{{ route('scolarite.demandes') }}">Rejoindre une école</a></p>
        @endif
        <p><a class="lien-compte" href="{{ route('representation.index') }}">Représenter une école</a></p>
        <p><a class="lien-compte" href="{{ route('annuaire') }}/">Voir les pages publiques</a></p>
    @endforelse
</x-mise-en-page>
