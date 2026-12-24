@use('App\Support\Demandes\Place')
@use('App\Support\DatesScolaires')
<x-mise-en-page titre="Vérifier la représentation">
    <x-ui.vers-a-traiter/>
    <p>Vérifie la fonction sur ce site à partir d’un contact indépendant ou d’une rencontre. L’acceptation de l’invitation est nécessaire pour entrer.</p>
    @forelse ($demandes as $item)
        <article @class(['dossier', 'dossier-vise' => $item->id === $visee])>
            <x-representation :item="$item"/>
            <p>{{ $item->user->name }} · {{ $item->user->email }}</p>
            <form method="post" action="{{ Place::garder(route('admin.representation.decider',$item)) }}">
                @csrf
                <input type="hidden" name="revision" value="{{ $item->revision }}">
                <label>Réponse à la personne <textarea name="message" required maxlength="500"></textarea></label>
                <button name="geste" value="refuser">Refuser</button>
                @if ($item->status === 'envoyee')
                    <button name="geste" value="preciser" class="secondaire">Demander une précision</button>
                    <details>
                        <summary>Confirmer après vérification</summary>
                        <label>Contact
                            <select name="canal">
                                <option value="">Choisir</option>
                                <option value="appel">Appel à un numéro indépendant</option>
                                <option value="sur_place">Rencontre sur place</option>
                            </select>
                        </label>
                        <label>Date de vérification <input type="date" name="date" max="{{ DatesScolaires::aujourdhui() }}"></label>
                        <label>Note privée, sans pièce d’identité <textarea name="note" maxlength="300"></textarea></label>
                        <label><input type="checkbox" name="independant" value="1"> J’ai confirmé la fonction par une source indépendante de la demande.</label>
                        <button name="geste" value="inviter">Confirmer et inviter</button>
                    </details>
                @endif
            </form>
        </article>
    @empty
        <x-ui.vide>Aucune demande à vérifier.</x-ui.vide>
    @endforelse
    {{ $demandes->links() }}
</x-mise-en-page>
