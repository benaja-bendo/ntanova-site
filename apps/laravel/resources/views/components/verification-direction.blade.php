@props(['promoteur'=>false,'mode'=>'absence'])
@use('App\Support\DatesScolaires')
<label>{{ $promoteur ? 'Forme de la décision' : 'Source de vérification' }}
    <select name="canal" required>
        <option value="">Choisir</option>
        <option value="ecrit">Écrit</option>
        <option value="sur_place">Rencontre sur place</option>
        <option value="appel">Appel indépendant</option>
    </select>
</label>
<label>Date <input name="date" type="date" required max="{{ DatesScolaires::aujourdhui() }}"></label>
<label>Motif privé, sans pièce d’identité <textarea name="note" minlength="3" maxlength="300" required></textarea></label>
@if ($mode === 'public' || $mode === 'collectif')
    <label><input type="checkbox" name="accord" value="{{ $mode }}" required>
        {{ $mode === 'public' ? 'J’ai vérifié la décision de l’autorité compétente.' : 'J’ai vérifié l’accord de tous les promoteurs concernés.' }}</label>
@endif
<label><input name="confirmation" type="checkbox" required value="1">
    {{ $promoteur ? 'Je confirme cette désignation et sa date d’effet.' : 'J’ai vérifié cette responsabilité par une source indépendante.' }}</label>
