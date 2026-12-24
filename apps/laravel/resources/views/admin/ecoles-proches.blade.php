@use('App\Actions\Ecoles\ReconnaitreEcole')
@use('App\Enums\Publication')
{{-- Dans le formulaire de création : une seule réponse, un seul bouton, la saisie reste au-dessus. --}}
@php($identique = collect($proches)->contains('identique', true))
<fieldset class="rapprochement" id="proches">
    <legend><h3>Est-ce une de ces écoles ?</h3></legend>
    @if ($errors->has('reponse'))
        <x-erreur champ="reponse" viser/>
    @else
        <p class="indication">Rien n’est encore créé. Comparez, puis choisissez une seule réponse.</p>
    @endif
    @foreach ($proches as $proche)
        @php($connu = $proche['site'])
        <article class="dossier" aria-labelledby="proche-{{ $connu->id }}">
            <input type="hidden" name="vues[]" value="{{ $connu->id }}">
            <div class="titre-ecole">
                @if ($proche['photo'])
                    <img class="size-20 shrink-0 rounded-md object-cover" src="{{ $proche['photo'] }}" width="80" height="80" loading="lazy" alt="Photo de {{ $connu->institution->name }}">
                @else
                    <x-rond-ecole :ecole="$connu->institution"/>
                @endif
                <p class="m-0">
                    <strong id="proche-{{ $connu->id }}">{{ $connu->institution->name }}</strong><br>
                    {{ $connu->nomEtVille() }}@if ($connu->public_number) · nº {{ $connu->public_number }}@endif
                    <span class="pastille-etat {{ $connu->publication === Publication::Publiee ? 'pastille-publie' : 'pastille-incomplet' }}">{{ ReconnaitreEcole::etat($connu) }}</span><br>
                    <span class="indication">{{ Str::ucfirst(implode(', ', $proche['raisons'])) }}</span>
                </p>
            </div>
            <div>
                <label><input type="radio" name="reponse" value="meme:{{ $connu->id }}" required> <span><strong>C’est la même</strong><br>{{ ($depuisReleve ?? false) ? 'Comparer avec sa fiche' : 'Ouvrir sa fiche' }}, sans rien créer</span></label>
                @unless ($proche['meme_ecole'])
                    <label><input type="radio" name="reponse" value="site:{{ $connu->id }}"> <span><strong>Un autre site de cette école</strong><br>Même établissement, autre lieu</span></label>
                @endunless
            </div>
        </article>
    @endforeach
    @if ($identique)
        <p class="attention">Le nom et le lieu sont exactement les mêmes. Pour une autre école, corrigez plus haut le nom, le quartier ou le nom du site.</p>
    @else
        <label><input type="radio" name="reponse" value="autre" @checked(old('reponse') === 'autre')> <span><strong>{{ $ecole ? 'Non, c’est bien un nouveau site' : 'Non, c’est une autre école' }}</strong><br>Créer un brouillon et garder la raison</span></label>
        <label for="raison-proches">Pourquoi ce n’est pas la même ?</label>
        <span class="champ-aide">Demandé seulement avec « Non ». Par exemple : « l’autre est à Dolisie ». La raison reste dans l’historique, sans nom ni numéro de personne.</span>
        <input id="raison-proches" name="raison" maxlength="200" value="{{ old('raison') }}">
        <x-erreur champ="raison" viser/>
    @endif
</fieldset>
