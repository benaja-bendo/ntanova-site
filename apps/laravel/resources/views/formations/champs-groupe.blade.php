@use('App\Support\Enseignement')
@php
    $valeur = fn ($champ,$existant) => $initial ? $existant : ($saisie[$champ] ?? '');
    $creneaux = $initial ? array_map(fn ($seance) => ['jour'=>$seance['day'],'debut'=>$seance['start'],'fin'=>$seance['end']], $session['slots'] ?? []) : $saisie['seances'];
    $nombre = min(21,max(2,count($creneaux)+($mode === 'creneau' ? 1 : 0)));
@endphp
<label for="groupe">Nom du groupe (obligatoire)</label>
<input id="groupe" name="groupe" required maxlength="100" value="{{ $valeur('groupe',$session['title'] ?? null) }}" placeholder="Débutants du soir">
<x-erreur champ="groupe" viser/>
<label for="etat">Places</label>
<select name="etat" id="etat">
    <option value="inconnu">À confirmer</option>
    <option value="complet" @selected($valeur('etat',($session['full'] ?? false) ? 'complet' : 'inconnu') === 'complet')>Groupe complet</option>
</select>
<div class="champs-paires">
    <label>Date de début, si connue<input type="date" name="debut" value="{{ $valeur('debut',$session['starts_on'] ?? null) }}"></label>
    <label>Date de fin, si connue<input type="date" name="fin" value="{{ $valeur('fin',$session['ends_on'] ?? null) }}"></label>
</div>
<x-erreur champ="debut" viser/>
<x-erreur champ="fin" viser/>
<h2>Séances de la semaine</h2>
<p class="indication">Une ligne par séance. Les lignes inutilisées restent entièrement vides. Les heures sont celles du Congo.</p>
@for ($i=0;$i<$nombre;$i++)
    <fieldset>
        <legend>Séance {{ $i+1 }}</legend>
        @foreach (['', '.jour', '.debut', '.fin'] as $champ)
            <x-erreur :champ="'seances.'.$i.$champ" viser/>
        @endforeach
        <label for="jour-{{ $i }}">Jour</label>
        <select name="seances[{{ $i }}][jour]" id="jour-{{ $i }}">
            <option value="">Choisir un jour</option>
            @foreach (Enseignement::JOURS as $cle=>$libelle)
                <option value="{{ $cle }}" @selected((int) ($creneaux[$i]['jour'] ?? 0) === $cle)>{{ $libelle }}</option>
            @endforeach
        </select>
        <div class="grid grid-cols-2 gap-3">
            <label>Début<input type="time" name="seances[{{ $i }}][debut]" value="{{ $creneaux[$i]['debut'] ?? '' }}"></label>
            <label>Fin<input type="time" name="seances[{{ $i }}][fin]" value="{{ $creneaux[$i]['fin'] ?? '' }}"></label>
        </div>
    </fieldset>
@endfor
@if ($nombre < 21)
    <button class="secondaire" name="geste" value="creneau" formnovalidate>Ajouter une séance</button>
@endif
