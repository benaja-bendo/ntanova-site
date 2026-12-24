import { expect, it } from 'vitest';
import { nouvelleFiche } from '@/domain/fiche';
import { ecrire, useEcriture } from '@/stores/ecriture';

it('téléphone plein : l’écriture refusée se dit et se rejoue, une seule fois, quand la place revient', async () => {
  let plein = true;
  let gardees = 0;
  const fiche = nouvelleFiche('fiche-1', '2026-12-24T08:00:00.000Z', null);
  const refusee = () => useEcriture.getState().refusee;
  await ecrire(fiche, async () => {
    if (plein) throw new DOMException('Plus de place.', 'QuotaExceededError');
    gardees += 1;
  });
  expect(refusee()?.fiche).toBe(fiche);

  await refusee()?.reessayer();
  expect([refusee()?.fiche, gardees]).toEqual([fiche, 0]);

  plein = false;
  await refusee()?.reessayer();
  expect([refusee(), gardees]).toEqual([null, 1]);
});
