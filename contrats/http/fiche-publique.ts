import { z } from '../../src/modele/zod';
import { listes } from '../../src/modele/listes';

// GET /api/v1/ecoles/{numero}. Toute nouvelle donnée publiée doit être revue explicitement.
export const fichePubliqueV1 = z.strictObject({
  data: z.strictObject({
    numero: z.string().regex(/^[0-9]{6}$/),
    chemin: z.string().regex(/^\/ecoles\/[a-z0-9-]+-[0-9]{6}\/$/),
    nom: z.string().min(1),
    etiquette: z.string().nullable(),
    ville: z.string().min(1),
    arrondissement: z.string().nullable(),
    niveaux: z.array(z.enum(listes.niveau)),
    horaires: z.array(z.enum(listes.study_shift)),
  }),
});

export const erreurFicheV1 = z.strictObject({
  erreur: z.enum(['introuvable', 'methode_refusee', 'indisponible']),
});
