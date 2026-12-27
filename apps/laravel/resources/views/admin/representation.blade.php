@use('App\Enums\Publication')
@use('App\Support\AccesEnPhrases')
@use('App\Support\DatesScolaires')
@use('App\Support\Demandes\Place')
@use('App\Support\Enseignement')
<x-mise-en-page titre="Demandes pour représenter une école" :retour="Place::versATraiter()">
    <p class="indication">Une personne dit agir pour une école. Vérifie-le par un numéro que tu connais déjà, ou sur place.</p>
    @forelse ($demandes as $item)
        @php
            $d = $details[$item->id];
            $qui = $item->user;
            $ecole = $item->campus->institution?->name ?? 'École indisponible';
            $public = $item->campus->institution && $item->campus->publication === Publication::Publiee && $item->campus->public_slug ? $item->campus->adressePublique() : null;
            $action = Place::garder(route('admin.representation.decider', $item));
            $repris = old('formulaire');
            $est = fn (string $geste): bool => $repris === $item->id.'-'.$geste;
        @endphp
        <article id="demande-{{ $item->id }}" @class(['dossier', 'dossier-vise' => $item->id === $visee])>
            <h2>{{ $qui->name }} · {{ $ecole }}</h2>
            <dl class="qui-ou">
                <div><dt>Personne</dt><dd>{{ $qui->name }}<br><a href="{{ route('admin.utilisateurs.voir', $qui) }}">{{ $qui->email }}</a></dd></div>
                <div><dt>École</dt><dd>{{ $ecole }} · {{ $item->campus->nomEtVille() }}@if ($public)<br><a href="{{ $public }}">Voir sa page publique</a>@endif</dd></div>
                <div><dt>Rôle demandé</dt><dd>{{ $item->role->libelle() }}</dd></div>
                <div><dt>Demandé le</dt><dd>{{ Enseignement::date($item->created_at->copy()->timezone('Africa/Brazzaville')) }}@if ($item->status === 'precision') · tu attends sa réponse @endif</dd></div>
            </dl>

            <h3>Sa preuve</h3>
            @foreach ($item->dialogue as $msg)
                <p><strong>{{ $msg['auteur'] === 'NTanova' ? 'NTanova' : $qui->name }}</strong> · {{ $msg['texte'] }}</p>
            @endforeach
            <p class="attention">{{ $d['declaree'] ? 'Cette personne a aussi déclaré l’école, et NTanova a reconnu le lieu.' : 'Aucune pièce : seulement ce qu’elle écrit.' }} Rien ne prouve encore sa fonction.</p>

            <h3>Ce qu’elle pourra faire</h3>
            <p>{{ AccesEnPhrases::phrase($item->role, []) }}</p>

            <h3>Qui a déjà un accès ici</h3>
            @if ($d['acces']->isEmpty() && $d['invitations']->isEmpty() && $d['autres']->isEmpty())
                <p>Personne, et aucune autre demande.</p>
            @else
                <ul>
                    @foreach ($d['acces'] as $un)<li><a href="{{ route('admin.utilisateurs.voir', $un->user_id) }}">{{ $un->user->name }}</a> · {{ $un->libelle() }} · {{ $un->etatLisible() }}</li>@endforeach
                    @foreach ($d['invitations'] as $un)<li>{{ $un->destinataire() }} · {{ $un->libelle() }} · invitation sans réponse</li>@endforeach
                    @foreach ($d['autres'] as $un)<li><a href="{{ route('admin.utilisateurs.voir', $un->user_id) }}">{{ $un->user->name }}</a> · {{ $un->role->libelle() }} · autre demande</li>@endforeach
                </ul>
            @endif

            <div class="decisions-releve">
                @if ($item->status === 'envoyee' && $d['empechement'])
                    <x-ui.message>{{ $d['empechement'] }}</x-ui.message>
                    @if ($item->campus->institution)<p><a class="lien-compte" href="{{ route('admin.gouvernance.voir', $item->campus->institution_id) }}">Voir qui dirige cette école</a></p>@endif
                @elseif ($item->status === 'envoyee')
                    <details class="dossier" @if ($est('inviter')) open @endif>
                        <summary>J’ai vérifié, l’inviter</summary>
                        <form method="post" action="{{ $action }}" @if ($est('inviter')) id="saisie" data-non-envoye @endif>
                            @csrf
                            <input type="hidden" name="revision" value="{{ $item->revision }}">
                            <input type="hidden" name="formulaire" value="{{ $item->id }}-inviter">
                            <x-canal-verification :id="$item->id" :choix="['appel' => 'Appel à un numéro trouvé ailleurs que dans sa demande', 'sur_place' => 'Rencontre sur place']" :repris="$est('inviter')"/>
                            <x-ui.champ nom="date" :id="'date-'.$item->id" libelle="Jour de la vérification" type="date" required :max="DatesScolaires::aujourdhui()" :fautif="$est('inviter')" :value="$est('inviter') ? old('date') : ''"/>
                            <x-ui.champ nom="note" :id="'note-'.$item->id" libelle="Qui a confirmé, et comment" aide="Reste entre nous. Jamais de pièce d’identité." :lignes="2" maxlength="300" required :fautif="$est('inviter')">{{ $est('inviter') ? old('note') : '' }}</x-ui.champ>
                            <x-ui.champ nom="message" :id="'accueil-'.$item->id" libelle="Ta réponse à la personne" :lignes="2" minlength="3" maxlength="500" required :fautif="$est('inviter')">{{ $est('inviter') ? old('message') : '' }}</x-ui.champ>
                            <label><input type="checkbox" name="independant" value="1" required @checked($est('inviter') && old('independant'))> J’ai vérifié sa fonction sans passer par cette personne.</label>
                            @if ($est('inviter') && $errors->has('independant'))<p class="erreur" role="alert">{{ $errors->first('independant') }}</p>@endif
                            <x-ui.bouton name="geste" value="inviter">Relire avant d’inviter</x-ui.bouton>
                        </form>
                    </details>
                @endif
                @if ($item->status === 'envoyee')
                    <details class="dossier" @if ($est('preciser')) open @endif>
                        <summary>Lui poser une question</summary>
                        <form method="post" action="{{ $action }}" @if ($est('preciser')) id="saisie" data-non-envoye @endif>
                            @csrf
                            <input type="hidden" name="revision" value="{{ $item->revision }}">
                            <input type="hidden" name="formulaire" value="{{ $item->id }}-preciser">
                            <x-ui.champ nom="message" :id="'question-'.$item->id" libelle="Ta question" :lignes="2" minlength="3" maxlength="500" required :fautif="$est('preciser')">{{ $est('preciser') ? old('message') : '' }}</x-ui.champ>
                            <x-ui.bouton name="geste" value="preciser" second>Envoyer la question</x-ui.bouton>
                        </form>
                    </details>
                @endif
                <details class="decisions-rares" @if ($est('refuser')) open @endif>
                    <summary>Refuser cette demande</summary>
                    <form method="post" action="{{ $action }}" @if ($est('refuser')) id="saisie" data-non-envoye @endif>
                        @csrf
                        <input type="hidden" name="revision" value="{{ $item->revision }}">
                        <input type="hidden" name="formulaire" value="{{ $item->id }}-refuser">
                        <x-ui.champ nom="message" :id="'refus-'.$item->id" libelle="Ta réponse à la personne" :lignes="2" minlength="3" maxlength="500" required :fautif="$est('refuser')">{{ $est('refuser') ? old('message') : '' }}</x-ui.champ>
                        <x-ui.bouton name="geste" value="refuser">Relire avant de refuser</x-ui.bouton>
                    </form>
                </details>
            </div>
        </article>
    @empty
        <x-ui.vide>Aucune demande à vérifier.</x-ui.vide>
    @endforelse
    {{ $demandes->links() }}
</x-mise-en-page>
