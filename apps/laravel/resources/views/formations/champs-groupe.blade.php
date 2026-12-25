@use('App\Support\Enseignement')
@php
    $valeur = fn ($champ,$existant) => $initial ? $existant : ($saisie[$champ] ?? '');
    // Les jours qui ont les mêmes heures ne font qu'une question.
    $seances = $initial ? ($session['slots'] ?? []) : array_map(fn (array $s): array => ['day' => (int) ($s['jour'] ?? 0), 'start' => $s['debut'] ?? '', 'end' => $s['fin'] ?? ''], $saisie['seances']);
    $plages = ($saisie['plages'] ?? []) ?: array_values(collect($seances)->groupBy(fn (array $s): string => $s['start'].'|'.$s['end'])
        ->map(fn ($memes): array => ['jours' => $memes->pluck('day')->all(), 'debut' => $memes->first()['start'], 'fin' => $memes->first()['end']])->all());
    $nombre = min(21, max(1, count($plages) + ($mode === 'creneau' ? 1 : 0)));
    $plus = $errors->hasAny(['etat', 'debut', 'fin']) || $valeur('etat', ($session['full'] ?? false) ? 'complet' : 'inconnu') === 'complet' || filled($valeur('debut', $session['starts_on'] ?? null)) || filled($valeur('fin', $session['ends_on'] ?? null));
@endphp
<label for="groupe">Nom du groupe (obligatoire)</label>
<input id="groupe" name="groupe" required maxlength="100" value="{{ $valeur('groupe',$session['title'] ?? null) }}" placeholder="Débutants du soir">
<x-erreur champ="groupe" viser/>
<h2 id="titre-seances">Quand ont lieu les cours ?</h2>
<div id="seances">
    @foreach (array_unique($errors->get('seances*') ? array_merge(...array_values($errors->get('seances*'))) : []) as $message)
        <p class="erreur" role="alert" tabindex="-1" autofocus>{{ $message }}</p>
    @endforeach
    @for ($i = 0; $i < $nombre; $i++)
        <div class="plage">
            <fieldset class="jours">
                <legend>{{ $i === 0 ? 'Quels jours ?' : 'À d’autres heures, quels jours ?' }}</legend>
                @foreach (Enseignement::JOURS as $cle => $libelle)
                    <label><input type="checkbox" name="plages[{{ $i }}][jours][]" value="{{ $cle }}" @checked(in_array($cle, $plages[$i]['jours'] ?? [], true))> {{ $libelle }}</label>
                @endforeach
            </fieldset>
            <x-erreur :champ="'plages.'.$i.'.jours'" viser/>
            <div class="grid grid-cols-2 gap-3">
                <label>De<input type="time" name="plages[{{ $i }}][debut]" value="{{ $plages[$i]['debut'] ?? '' }}"></label>
                <label>À<input type="time" name="plages[{{ $i }}][fin]" value="{{ $plages[$i]['fin'] ?? '' }}"></label>
            </div>
            <x-erreur :champ="'plages.'.$i.'.fin'" viser/>
        </div>
    @endfor
    @if ($nombre < 21)
        <button class="secondaire" name="geste" value="creneau" data-patience="Un instant…" formnovalidate>Ajouter d’autres heures</button>
    @endif
</div>
<details @if ($plus) open @endif>
    <summary>Places et dates (facultatif)</summary>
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
</details>
