<?php

// Scénario local, exclusivement sur la restauration sacrifiable. Aucun envoi extérieur.
use App\Actions\Formations\ConstaterFormation;
use App\Actions\Formations\ContenuFormation;
use App\Actions\Formations\ProposerFormation;
use App\Actions\Formations\PublierFormation;
use App\Actions\Formations\SuivreFormation;
use App\Actions\Pages\ChangerPublication;
use App\Models\Campus;
use App\Models\ProgramProposal;
use App\Models\User;

require __DIR__.'/contexte-fictif.php';

if (basename($dossier) !== 'reprise' || ! is_file($dossier.'/restauration.json')) {
    throw new LogicException('Restauration fictive requise.');
}
$ordre = $argv[1] ?? '';
$versions = ['completer' => 0, 'corriger' => 1, 'groupe' => 2, 'retirer' => 3];
$site = Campus::query()->publiques()->where('public_number', 700001)->where('public_slug', 'centre-linguistique-les-palmiers')->sole();
if ($ordre === 'constater') {
    $item = ProgramProposal::where('campus_id', $site->id)->whereIn('status', ProgramProposal::A_VERIFIER)->sole();
    if (! app(ConstaterFormation::class)->handle($item, 'http://ntanova.localhost:18081')) {
        throw new LogicException('Contenu servi différent de la proposition.');
    }
    echo "Affichage anonyme conforme.\n";

    return;
}
if (($versions[$ordre] ?? null) !== $site->page_version) {
    throw new LogicException('Étape inattendue. Vérifier la révision du jeu.');
}
$publication = User::whereEmail('publication@exemple.test')->sole();
if ($ordre === 'retirer') {
    app(ChangerPublication::class)->handle($publication, $site->id, $site->page_version, 'Retrait fictif en cours de lecture', true);

    return;
}
$decideur = User::whereEmail('decideur@exemple.test')->sole();
$assiste = $ordre === 'completer';
$auteur = User::whereEmail($assiste ? 'relecteur@exemple.test' : 'centre@exemple.test')->sole();
$mandat = $assiste ? null : $site->memberships()->where('user_id', $auteur->id)->sole();
$cours = $site->programs()->where('public_code', 'anglais')->sole();
$operation = $ordre === 'groupe' ? 'retirer_groupe' : 'modifier_groupe';
$jour = ContenuFormation::jour();
$proposer = app(ProposerFormation::class);
$suivre = app(SuivreFormation::class);
$ouvrir = fn ($demande) => $proposer->ouvrir($auteur, $site, $mandat, $operation, $cours->id, 'debutants', $demande);
$dossierFormation = $ouvrir(null);
if ($assiste) {
    $demande = $proposer->demander($auteur, $dossierFormation, [
        'preuve' => $proposer->formulaire($dossierFormation), 'manque' => 'horaires', 'origine' => 'relecture',
        'question' => 'Quel est le premier créneau du groupe débutant ?', 'suivi' => $jour,
    ]);
    $suivre->agir($auteur, $site->id, $demande->id, null, ['geste' => 'contacter', 'revision' => 1, 'canal' => 'appel', 'date' => $jour, 'effectue' => 1]);
    $suivre->agir($auteur, $site->id, $demande->id, null, ['geste' => 'recueillir', 'revision' => 2, 'date' => $jour, 'reponse' => 'Créneau fictif le lundi à 18 h 15', 'origine_confirmee' => 1]);
    $dossierFormation = $ouvrir($demande->refresh());
}
$apercu = $proposer->apercu($dossierFormation, [
    'preuve' => $proposer->formulaire($dossierFormation), 'date' => $jour, 'groupe' => 'Débutants du soir', 'etat' => 'inconnu',
    'seances' => [['jour' => 1, 'debut' => $assiste ? '18:15' : '19:15', 'fin' => '20:30']], 'motif' => 'Fin du groupe fictif',
]);
$item = $proposer->envoyer($auteur, $dossierFormation, $apercu['preuve']);
$suivre->agir($decideur, $site->id, $item->id, null, ['geste' => 'approuver', 'revision' => $item->revision]);
app(PublierFormation::class)->handle($publication,$site->id,$item->id,$item->refresh()->revision);
