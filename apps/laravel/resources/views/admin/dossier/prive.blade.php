@use('App\Models\SchoolReport')
@use('App\Models\SchoolReportContact')
@use('App\Support\Enseignement')
@use('App\Support\MotsDuDossier')
@use('App\Support\TelephoneCongo')
{{-- Rien d'ici ne paraît sur la page publique. Un cadre en pointillés, pour que cela se voie sans lire. --}}
<section class="prive-dossier" id="prive" data-bloc="prive" aria-labelledby="titre-prive">
    <h2 id="titre-prive"><x-public.icone nom="acces"/>Privé, visible par NTanova seulement</h2>
    <dl>
        <div><dt>Qui représente l’école</dt>
            @forelse ($comptes as $compte)
                <dd>{{ $compte->role->libelle() }}@if ($peutVoirContactsPrives) : {{ $compte->user->name }}@endif @if ($compte->etatLisible() !== 'Actif')({{ $compte->etatLisible() }})@endif</dd>
            @empty
                <dd>Personne pour l’instant</dd>
            @endforelse
            @foreach ($invitations as $invitation)
                <dd>Invitation envoyée ({{ $invitation->role->libelle() }}), valable jusqu’au {{ Enseignement::date($invitation->expires_at) }}</dd>
            @endforeach
        </div>
        <div><dt>Espace de l’école</dt><dd>{{ MotsDuDossier::espace($site->private_status) }}</dd></div>
        <div><dt>D’où vient cette école</dt>
            <dd>{{ MotsDuDossier::origine($site->origin) }}@if ($site->profile_source) · {{ MotsDuDossier::source($site->profile_source) }}@endif @if ($site->profile_declared_on) · Déclarée le {{ Enseignement::date($site->profile_declared_on) }}@endif</dd>
            @foreach ($site->provenance_notes ?? [] as $note)
                <dd>{{ implode(' · ', array_filter([MotsDuDossier::source($note['origin'] ?? null), $note['source_label'] ?? null, filled($note['source_reference'] ?? null) ? 'Référence : '.$note['source_reference'] : null,
                    filled($note['source_date'] ?? null) ? 'datée du '.Enseignement::date($note['source_date']) : null, filled($note['saisi_le'] ?? null) ? 'notée le '.Enseignement::date($note['saisi_le']) : null])) }}</dd>
            @endforeach
            @if ($distinction)<dd>Créée malgré une ressemblance, raison notée : {{ $distinction }}</dd>@endif
        </div>
        <div><dt>D’où vient la position</dt><dd>{{ $site->latitude !== null && $site->longitude !== null ? MotsDuDossier::position($site->position_source) : 'Pas encore de position' }}</dd></div>
        @if ($peutVoirContactsPrives && $site->signboard_phone && $publique['telephone'] !== '+'.$site->signboard_phone)
            <div><dt>Numéro lu sur l’enseigne, pas affiché</dt><dd>{{ TelephoneCongo::lisible($site->signboard_phone) ?? $site->signboard_phone }}</dd>
                @if ($cacheDepuis)<dd>Caché depuis le retrait urgent du {{ Enseignement::date($cacheDepuis) }}. Il ne paraîtra pas tant que l’école ne donne pas un numéro.</dd>@endif
            </div>
        @endif
        @if ($diagnostic['expirations'] !== [])
            <div><dt>Accords à revoir</dt>
                @foreach ($diagnostic['expirations'] as $fin)
                    <dd>{{ $fin['libelle'] }}@if ($fin['date'] !== '') : {{ Enseignement::date($fin['date']) }}@endif</dd>
                @endforeach
            </div>
        @endif
        <div><dt>Avant de relancer l’école</dt><dd>{{ $diagnostic['recommandation_terrain'] }}</dd></div>
        @if ($missions->isNotEmpty())
            <div><dt>Missions des relais</dt>
                @foreach ($missions as $mission)
                    <dd>{{ $mission->title }} · {{ MotsDuDossier::mission($mission->status) }} · {{ $peutVoirContactsPrives ? $mission->relais?->name ?? 'Relais' : 'Relais' }} · {{ Enseignement::date($mission->created_at) }}</dd>
                @endforeach
            </div>
        @endif
        @if ($signalements->isNotEmpty())
            <div><dt>Relevés et signalements</dt>
                @foreach ($signalements as $releve)
                    <dd>
                        <a href="{{ $ici->sur(route('admin.signalements.examiner', $releve)) }}">{{ SchoolReport::SOURCES[$releve->origin] ?? 'Relevé' }}, {{ Enseignement::date($releve->created_at) }}</a>
                        · {{ SchoolReport::ETATS[$releve->status] ?? 'État non précisé' }}
                        @if ($peutVoirContactsPrives)
                            @foreach ($releve->contacts as $contact)
                                @php($personne = $contact->details)
                                <br>{{ $personne['nom'] ?? 'Contact' }} ({{ SchoolReportContact::FONCTIONS[$personne['fonction'] ?? ''] ?? 'Direction' }})@if (! empty($personne['accord']) && filled($personne['whatsapp'] ?? null)) : {{ TelephoneCongo::lisible($personne['whatsapp']) ?? $personne['whatsapp'] }}@endif
                            @endforeach
                        @endif
                    </dd>
                @endforeach
            </div>
        @endif
    </dl>
    @unless ($peutVoirContactsPrives)
        <p class="indication">Les noms et les numéros privés restent masqués pour ton rôle.</p>
    @endunless
    @if ($niveau)
        @include('admin.niveau-site')
    @endif
</section>
