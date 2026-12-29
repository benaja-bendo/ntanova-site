@use('App\Actions\Gouvernance\DesaccordOuvert')
@use('App\Support\AdressesEcole')
@use('App\Support\Enseignement')
{{-- La page de l'école avant sa mise en ligne : elle la lit en entier, puis dit oui ou non. Aucune source, aucun nom de NTanova ici. --}}
@php
    $desaccord = DesaccordOuvert::sur($site);
    $refus = $page->raisonDuRefus();
    $aRepondre = $page->status === 'a_confirmer' && ! $changee && $peutRepondre && $page->confirmation_due_at->isFuture();
    $action = AdressesEcole::pageProposee($site, $mandat, 'repondre', $page->id);
@endphp
<x-mise-en-page :mandat="$mandat" :titre="'Page publique · '.$site->displayName()" :ecole="$site->institution">
    <x-contexte :mandat="$mandat"/>
    <p><x-ui.etat ton="incomplet">Page pas encore en ligne</x-ui.etat></p>

    @if ($changee)
        <x-ui.message>NTanova a changé cette page depuis l’envoi. Vous lirez ici la page corrigée avant qu’elle paraisse.</x-ui.message>
    @elseif ($page->status === 'confirmee')
        <p><strong>Vous avez confirmé cette page le {{ Enseignement::date($page->updated_at) }}.</strong> {{ $desaccord ? DesaccordOuvert::VERIFIE.' Votre page attend.' : 'NTanova va la mettre en ligne.' }} Si elle change avant, vous la relirez.</p>
    @elseif ($page->status === 'refusee')
        <p><strong>{{ $page->accordRetire(true) ?? 'Vous avez refusé cette page le '.Enseignement::date($page->updated_at).'.' }}</strong> Rien n’est paru. NTanova la corrige, puis vous l’envoie de nouveau.</p>
        @if ($refus)<p>Votre raison : « {{ $refus }} »</p>@endif
    @elseif ($page->status === 'a_confirmer' && $page->confirmation_due_at->isFuture())
        <p>NTanova a préparé la page de votre école. <strong>Les familles ne la voient pas encore.</strong> Lisez-la en entier : c’est ce qu’elles verront. Puis dites si elle peut paraître.</p>
        <p class="indication">Vous pouvez répondre jusqu’au {{ Enseignement::date($page->confirmation_due_at) }}.</p>
        @if ($aRepondre)<p class="ma-page-barre"><x-ui.bouton href="#repondre" second>Aller à la réponse</x-ui.bouton></p>@endif
    @elseif (in_array($page->status, ['a_confirmer', 'sans_reponse'], true))
        <p>Le délai de 30 jours est passé : rien n’est paru. NTanova peut vous envoyer la page de nouveau.</p>
    @else
        <p>NTanova corrige votre page. Vous la lirez ici avant qu’elle paraisse.</p>
    @endif

    @if ($lue)
        <article class="dossier fiche" data-page-proposee aria-label="La page que verront les familles">
            {{ $lue }}
            @if ($photos->isNotEmpty())
                <section aria-labelledby="titre-photos-proposees">
                    <h2 id="titre-photos-proposees">Photos</h2>
                    <div class="galerie">
                        @foreach ($photos as $photo)
                            @php($image = $photo->payload['apres'] ?? [])
                            <x-photo-retiree :item="$photo" :site="$site" ecole/>
                            <figure>
                                <img src="{{ AdressesEcole::pageProposee($site, $mandat, 'photo', $photo->id) }}" alt="{{ $image['alt_text'] ?? 'Photo '.$loop->iteration }}" width="{{ $image['width'] ?? 800 }}" height="{{ $image['height'] ?? 600 }}" loading="lazy">
                                @if (filled($image['caption'] ?? null))<figcaption>{{ $image['caption'] }}</figcaption>@endif
                            </figure>
                        @endforeach
                    </div>
                </section>
            @endif
        </article>
    @endif

    @if ($aRepondre)
        <x-ui.bloc id="repondre" aria-labelledby="titre-repondre">
            <h2 id="titre-repondre" class="mt-0">Cette page peut-elle paraître ?</h2>
            <p>{{ $desaccord ? DesaccordOuvert::VERIFIE.' Si vous dites oui, elle paraîtra après cette vérification.' : 'Si vous dites oui, NTanova la met en ligne.' }} Vous pourrez toujours demander une correction ensuite.</p>
            <form method="post" action="{{ $action }}">
                @csrf
                <input type="hidden" name="revision" value="{{ $page->revision }}">
                <button name="geste" value="confirmer">Oui, cette page peut paraître</button>
            </form>
            <details class="reponse-refus" @if ($errors->has('message')) open @endif>
                <summary>Non, quelque chose ne va pas</summary>
                <form method="post" action="{{ $action }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $page->revision }}">
                    <x-ui.champ nom="message" libelle="Que faut-il corriger ? NTanova lira votre raison (obligatoire)" lignes="3" maxlength="500" required :autofocus="$errors->has('message')">{{ old('message') }}</x-ui.champ>
                    <button name="geste" value="refuser" class="secondaire">Ne pas la faire paraître</button>
                </form>
            </details>
        </x-ui.bloc>
    @elseif ($page->status === 'a_confirmer' && ! $changee && ! $peutRepondre)
        <x-ui.message>Vous pouvez lire cette page, mais pas la confirmer. La direction de l’école, ou la personne responsable de sa page, doit répondre.</x-ui.message>
    @elseif ($page->status === 'confirmee' && ! $changee && $page->confirmed_by === auth()->id())
        <details class="reponse-refus">
            <summary>Retirer mon accord</summary>
            <form method="post" action="{{ $action }}">
                @csrf
                <input type="hidden" name="revision" value="{{ $page->revision }}">
                <p>La page ne paraîtra pas. NTanova vous enverra une page corrigée.</p>
                <button name="geste" value="annuler" class="secondaire">Retirer mon accord</button>
            </form>
        </details>
    @endif

    <p><a class="lien-compte" href="{{ AdressesEcole::espace($mandat, $site) }}">Retour à mon espace école</a></p>
</x-mise-en-page>
