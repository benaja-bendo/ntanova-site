{{-- La même messagerie que la famille, vue de l'école : une conversation par personne et par lieu, sans son nom. --}}
@php
    $ouverte = $fil !== null;
    // Le titre suit le dernier message, comme la ligne de la liste.
    $tete = $ouverte ? $fil->sortByDesc(fn ($q) => $q->dateDernierMessage()->getTimestamp())->first() : null;
    $titre = $tete ? ($tete->context_label ?: \App\Models\SchoolEnquiry::SUJETS[$tete->topic]) : null;
    $close = $ouverte && $fil->every(fn ($q) => $q->estClos());
    $signalee = $ouverte && $fil->contains(fn ($q) => $q->abuse_reported_at !== null);
    $liste = \App\Support\AdressesEcole::questions($mandat);
    $vers = fn (?string $vue) => $vue ? $liste.(str_contains($liste, '?') ? '&' : '?').'voir='.$vue : $liste;
@endphp
<x-mise-en-page :mandat="$mandat" :titre="$titre ?? 'Questions reçues'" :ecole="$mandat->institution"
    :retour="$ouverte ? ['adresse' => \App\Support\AdressesEcole::questions($mandat), 'libelle' => 'Toutes les questions'] : null">
    <x-slot:entete>
        <h1 @class(['messagerie-titre', 'messagerie-titre-repli' => $ouverte])>Questions reçues</h1>
    </x-slot:entete>
    @unless ($ouverte)<x-contexte :mandat="$mandat"/>@endunless

    @if ($conversations->total() === 0 && $voir === null)
        <div class="messagerie-vide">
            <span class="messagerie-vide-image"><x-public.icone nom="message"/></span>
            <h2>Aucune question pour le moment</h2>
            <p>Les questions posées depuis votre page arrivent ici.</p>
        </div>
    @else
        <div @class(['messagerie', 'messagerie-ouverte' => $ouverte])>
            <nav class="conv-liste" aria-label="Conversations">
                <div class="conv-onglets">
                    @foreach ([null => 'Toutes', 'a-repondre' => 'À répondre', 'terminees' => 'Terminées'] as $vue => $nom)
                        <a href="{{ $vers($vue ?: null) }}" @if ((string) $voir === (string) $vue) aria-current="true" @endif>{{ $nom }}@if ($vue === 'a-repondre' && $aRepondre) <b>{{ $aRepondre }}</b>@endif</a>
                    @endforeach
                </div>
                @if ($conversations->total() === 0)
                    <p class="conv-rien">{{ $voir === 'terminees' ? 'Aucune conversation terminée.' : 'Rien à répondre.' }}</p>
                @endif
                <ul>
                    @foreach ($conversations as $conversation)
                        <x-dialogue.conversation-ecole :conversation="$conversation" :mandat="$mandat" :lieu="$plusieursLieux" :voir="$voir"
                            :ouverte="$tete !== null && $conversation['cle'] === $tete->user_id.'|'.$tete->campus_id"/>
                    @endforeach
                </ul>
                {{ $conversations->links() }}
            </nav>

            @if ($ouverte)
                <section @class(['conv-fil', 'conv-fil-clos' => $close]) aria-labelledby="titre-conversation">
                    <header class="conv-tete">
                        <span class="conv-rond" aria-hidden="true"><x-public.icone nom="compte"/></span>
                        <div>
                            <h2 id="titre-conversation">{{ $titre }}</h2>
                            <p>{{ $plusieursLieux ? $tete->destination : 'Nom non communiqué' }}</p>
                        </div>
                        <details class="conv-menu">
                            <summary aria-label="Options de la conversation"><x-public.icone nom="options"/></summary>
                            <div>
                                @if ($page)<a href="{{ $page['url'] }}"><x-public.icone nom="ecole"/>{{ $page['libelle'] }}</a>@endif
                                @unless ($close)
                                    <details class="conv-geste-menu">
                                        <summary><x-public.icone nom="acces"/>Terminer la conversation</summary>
                                        <p>Définitif. Les messages restent lisibles.</p>
                                        <form method="post" action="{{ \App\Support\AdressesEcole::questionClore($mandat, $tete) }}">
                                            @csrf
                                            <button type="submit">Oui, terminer</button>
                                        </form>
                                    </details>
                                @endunless
                                @unless ($signalee)
                                    <details class="conv-geste-menu" @if ($errors->has('motif')) open @endif>
                                        <summary><x-public.icone nom="alerte"/>Signaler un abus</summary>
                                        <form method="post" action="{{ \App\Support\AdressesEcole::questionSignaler($mandat, $tete) }}">
                                            @csrf
                                            <label for="motif-abus">Message insultant ou abusif&nbsp;: dites pourquoi</label>
                                            <textarea id="motif-abus" name="motif" rows="3" minlength="3" maxlength="240" required></textarea>
                                            <p>NTanova lira l’échange, et la conversation se termine tout de suite.</p>
                                            <button type="submit" value="retirer">Signaler et terminer</button>
                                        </form>
                                    </details>
                                @endunless
                            </div>
                        </details>
                    </header>

                    <div class="conv-defile" tabindex="0">
                        <x-dialogue.fil :questions="$fil" :retours="$retours" :nouveau="$nouveau" pour="ecole"/>
                    </div>

                    <x-dialogue.saisie-ecole :fil="$fil" :mandat="$mandat" :liens="$liensMaPage" :pretes="$pretes" :erreur="$erreur" :reponse="$reponse" :choisie="$choisie"/>
                </section>
            @else
                <div class="conv-aucune">
                    <span class="messagerie-vide-image"><x-public.icone nom="message"/></span>
                    <p>Choisissez une conversation.</p>
                </div>
            @endif
        </div>
    @endif
</x-mise-en-page>
