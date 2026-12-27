@php($dest=route('enseignement.resultat',[$cours,$inscription]))
@php($refus=$errors->any() && old('eleve')===$inscription->id)
@if ($refus)<p class="erreur" role="alert" tabindex="-1" autofocus>{{ $errors->first() }}</p>@endif
@if ($retrait=$retraits->get($inscription->id))
    <p>Une note a été retirée le {{ $retrait->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') }}. L’élève et ses parents lisent « Note retirée ».</p>
@endif
@if (!$resultat?->published_at)
    @if ($resultat)
        <p>Brouillon · <strong>{{ $resultat->score }}/20</strong></p>
    @endif
    @if ($cours->permet('saisir'))
        <details @if ($refus) open @endif>
            <summary>Saisir une note</summary>
            <form method="post" action="{{ $dest }}">
                @csrf
                <input type="hidden" name="eleve" value="{{ $inscription->id }}">
                <input type="hidden" name="revision" value="{{ $resultat?->revision ?? 0 }}">
                <label>Évaluation fictive sur 20
                    <input type="number" min="0" max="20" name="note" required value="{{ $refus ? old('note') : $resultat?->score }}">
                </label>
                <button name="geste" value="saisir">Enregistrer le brouillon</button>
            </form>
        </details>
    @endif
    @if ($resultat && $cours->permet('saisir') && $resultat->auteur->user_id===auth()->id())
        <details>
            <summary>Effacer ce brouillon</summary>
            <form method="post" action="{{ $dest }}">
                @csrf
                <input type="hidden" name="eleve" value="{{ $inscription->id }}">
                <input type="hidden" name="revision" value="{{ $resultat->revision }}">
                <x-ui.confirmation>J’efface ce brouillon. L’élève et ses parents ne l’ont jamais vu.</x-ui.confirmation>
                <button class="secondaire" name="geste" value="effacer">Effacer le brouillon</button>
            </form>
        </details>
    @endif
    @if ($resultat && $cours->permet('publier'))
        <form method="post" action="{{ $dest }}">
            @csrf
            <input type="hidden" name="eleve" value="{{ $inscription->id }}">
            <input type="hidden" name="revision" value="{{ $resultat->revision }}">
            <x-ui.confirmation name="confirmation" value="on">Je confirme cette note pour cette inscription. {{ $lecteurs->get($inscription->id) }}</x-ui.confirmation>
            <button name="geste" value="publier">Communiquer la note</button>
        </form>
    @endif
@else
    <p>Résultat communiqué · <strong>{{ $resultat->score }}/20</strong></p>
    @if ($cours->permet('corriger') || $cours->permet('valider'))
        @php($attente=$resultat->attente)
        @if ($attente?->recevable())
            <p>{{ $attente->retrait() ? 'Retrait demandé' : 'Correction proposée · '.$attente->proposed_score.'/20' }}</p>
            <p>{{ $attente->reason }}</p>
            @if ($cours->permet('valider') && auth()->id()!==$attente->author_id)
                <form method="post" action="{{ $dest }}">
                    @csrf
                    <input type="hidden" name="eleve" value="{{ $inscription->id }}">
                    <input type="hidden" name="revision" value="{{ $resultat->revision }}">
                    <input type="hidden" name="correction" value="{{ $attente->id }}">
                    @if ($attente->retrait())
                        <label><input type="checkbox" name="confirmation"> J’ai vérifié que cette note doit être retirée. L’élève et ses parents liront « Note retirée », sans le chiffre.</label>
                        <button name="geste" value="accepter">Accepter le retrait</button>
                        <button class="secondaire" name="geste" value="refuser">Refuser le retrait</button>
                    @else
                        <label><input type="checkbox" name="confirmation"> J’ai vérifié la correction avant de la communiquer.</label>
                        <button name="geste" value="accepter">Valider la correction</button>
                        <button class="secondaire" name="geste" value="refuser">Refuser la correction</button>
                    @endif
                </form>
            @else
                <p>Une seconde personne doit statuer sur cette proposition : un autre professeur de ce cours, autorisé à valider. D’ici là, la note reste visible.</p>
            @endif
        @elseif ($cours->permet('corriger'))
            @if ($attente)<p>L’affectation du demandeur a pris fin. Refaites une demande si nécessaire.</p>@endif
            <details @if ($refus) open @endif>
                <summary>Proposer une correction</summary>
                <form method="post" action="{{ $dest }}">
                    @csrf
                    <input type="hidden" name="eleve" value="{{ $inscription->id }}">
                    <input type="hidden" name="revision" value="{{ $resultat->revision }}">
                    <label>Nouvelle note sur 20 <input type="number" min="0" max="20" name="note" required value="{{ $refus ? old('note') : '' }}"></label>
                    <label>Motif destiné à l’autre professeur <textarea name="motif" maxlength="300" required>{{ $refus ? old('motif') : '' }}</textarea></label>
                    <button name="geste" value="corriger">Soumettre à une autre personne</button>
                </form>
            </details>
            <details>
                <summary>Demander le retrait</summary>
                <form method="post" action="{{ $dest }}">
                    @csrf
                    <input type="hidden" name="eleve" value="{{ $inscription->id }}">
                    <input type="hidden" name="revision" value="{{ $resultat->revision }}">
                    <p>Pour une note donnée au mauvais élève. Un autre professeur de ce cours doit accepter. Ensuite, l’élève et ses parents liront « Note retirée », sans le chiffre ; ils l’ont peut-être déjà vu.</p>
                    <label>Motif destiné à l’autre professeur <textarea name="motif" maxlength="300" required></textarea></label>
                    <button class="secondaire" name="geste" value="retirer">Demander le retrait</button>
                </form>
            </details>
        @endif
    @endif
    @if ($cours->permet('valider') && $resultat->attente?->recevable() && auth()->id()!==$resultat->attente->author_id)
        {{-- La décision est entre ses mains, juste au-dessus. --}}
    @elseif (!$cours->permet('corriger'))
        <p>Vous ne pouvez pas corriger cette note. En cas d’erreur, adressez-vous à la direction de l’école : elle choisit qui peut proposer une correction.</p>
    @elseif (!$secondProfesseur)
        <p>Une correction ou un retrait doit être validé par un second professeur de ce cours : il n’y en a pas encore. Demandez à la direction de l’école d’en inviter un.</p>
    @endif
@endif
